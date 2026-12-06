// Package delegation hands application-authorized SSE responses to Caddy.
package delegation

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"mime"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/caddyserver/caddy/v2"
	"github.com/caddyserver/caddy/v2/caddyconfig/caddyfile"
	"github.com/caddyserver/caddy/v2/caddyconfig/httpcaddyfile"
	"github.com/caddyserver/caddy/v2/modules/caddyhttp"
	"go.uber.org/zap"
)

const (
	defaultTimeout = 5 * time.Minute
	maxFrameSize   = 1 << 20
	maxTopicLength = 4096
)

var errHubIdle = errors.New("hub sent nothing within idle_timeout")

func init() {
	caddy.RegisterModule(Handler{})
	httpcaddyfile.RegisterHandlerDirective("mercure_stream", func(h httpcaddyfile.Helper) (caddyhttp.MiddlewareHandler, error) {
		var m Handler

		return &m, m.UnmarshalCaddyfile(h.Dispenser)
	})
}

// Handler is invoked inside an intercept response route after the application returns.
type Handler struct {
	HubURL         string         `json:"hub_url"`
	LifecycleURL   string         `json:"lifecycle_url,omitempty"`
	LifecycleToken string         `json:"lifecycle_token,omitempty"`
	EndEvent       string         `json:"end_event,omitempty"`
	Timeout        caddy.Duration `json:"timeout,omitempty"`
	IdleTimeout    caddy.Duration `json:"idle_timeout,omitempty"`
	client         *http.Client
	logger         *zap.Logger
}

func (Handler) CaddyModule() caddy.ModuleInfo {
	return caddy.ModuleInfo{ID: "http.handlers.mercure_stream", New: func() caddy.Module { return new(Handler) }}
}

func (h *Handler) Provision(ctx caddy.Context) error {
	h.logger = ctx.Logger()
	if h.HubURL == "" {
		return errors.New("hub_url is required")
	}
	for name, endpoint := range map[string]string{"hub_url": h.HubURL, "lifecycle_url": h.LifecycleURL} {
		if endpoint == "" {
			continue
		}
		u, err := url.Parse(endpoint)
		if err != nil {
			return fmt.Errorf("%s: %w", name, err)
		}
		if u.Host == "" || (u.Scheme != "http" && u.Scheme != "https") || u.User != nil || u.RawQuery != "" || u.Fragment != "" {
			return fmt.Errorf("%s must be an absolute http or https URL without credentials, query or fragment", name)
		}
	}
	if (h.LifecycleURL == "") != (h.LifecycleToken == "") {
		return errors.New("lifecycle_url and lifecycle_token must be configured together")
	}
	if h.EndEvent == "" {
		h.EndEvent = "mercure-stream-end"
	}
	if strings.ContainsAny(h.EndEvent, "\r\n") {
		return errors.New("end_event must be a single SSE event name")
	}
	if h.Timeout == 0 {
		h.Timeout = caddy.Duration(defaultTimeout)
	}
	if h.Timeout < 0 || h.IdleTimeout < 0 {
		return errors.New("timeout and idle_timeout must not be negative")
	}
	transport, ok := http.DefaultTransport.(*http.Transport)
	if !ok {
		return errors.New("default transport is not an *http.Transport")
	}
	transport = transport.Clone()
	transport.ResponseHeaderTimeout = 10 * time.Second
	ctx.OnCancel(transport.CloseIdleConnections)
	h.client = &http.Client{Transport: transport, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}

	return nil
}

func (h *Handler) UnmarshalCaddyfile(d *caddyfile.Dispenser) error {
	for d.Next() {
		if !d.Args(&h.HubURL) {
			return d.ArgErr()
		}
		for d.NextBlock(0) {
			option := d.Val()
			var value string
			if !d.AllArgs(&value) {
				return d.ArgErr()
			}
			switch option {
			case "lifecycle_url":
				h.LifecycleURL = value
			case "lifecycle_token":
				h.LifecycleToken = value
			case "end_event":
				h.EndEvent = value
			case "timeout", "idle_timeout":
				duration, err := caddy.ParseDuration(value)
				if err != nil {
					return d.Errf("invalid %s: %v", option, err)
				}
				if option == "timeout" {
					h.Timeout = caddy.Duration(duration)
				} else {
					h.IdleTimeout = caddy.Duration(duration)
				}
			default:
				return d.Errf("unknown option %s", option)
			}
		}
	}

	return nil
}

func (h *Handler) ServeHTTP(w http.ResponseWriter, r *http.Request, _ caddyhttp.Handler) error {
	topic, token, err := readDelegation(w, r)
	if err != nil {
		return err
	}
	ctx, cancel := context.WithTimeoutCause(r.Context(), time.Duration(h.Timeout), errors.New("stream reached timeout"))
	defer cancel()
	ctx, abort := context.WithCancelCause(ctx)
	defer abort(nil)
	response, err := h.subscribe(ctx, topic, token)
	if err != nil {
		return caddyhttp.Error(http.StatusBadGateway, err)
	}
	defer response.Body.Close()
	state := "cancelled"
	// The disconnect callback must outlive the cancelled client request.
	defer func() { //nolint:contextcheck // detaching from the request context is the point
		if err := h.lifecycle(context.WithoutCancel(r.Context()), topic, state); err != nil {
			h.logger.Warn("stream lifecycle callback failed", zap.String("state", state), zap.Error(err))
		}
	}()
	if err = h.lifecycle(ctx, topic, "ready"); err != nil {
		if r.Context().Err() != nil {
			return nil
		}

		return caddyhttp.Error(http.StatusBadGateway, err)
	}
	w.Header().Set("Content-Type", "text/event-stream")
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("X-Accel-Buffering", "no")
	w.WriteHeader(http.StatusOK)
	controller := http.NewResponseController(w)
	if err = controller.Flush(); err != nil {
		return err
	}
	body, stop := watchIdle(response.Body, time.Duration(h.IdleTimeout), abort)
	defer stop()
	complete, err := copyEvents(w, body, h.EndEvent, controller.Flush)
	switch {
	case complete:
		state = "complete"
	case r.Context().Err() != nil:
		// The client is gone; nothing remains to report to it.
		h.logger.Debug("client disconnected from delegated stream", zap.String("topic", topic))

		return nil
	case err == nil:
		h.logger.Warn("hub closed the stream before the terminal event", zap.String("topic", topic))
	case context.Cause(ctx) != nil:
		err = fmt.Errorf("delegated stream aborted: %w", context.Cause(ctx))
	}

	return err
}

// readDelegation extracts the application's instructions and hides them, with its discarded entity headers, from the client.
func readDelegation(w http.ResponseWriter, r *http.Request) (string, string, error) {
	repl, ok := r.Context().Value(caddy.ReplacerCtxKey).(*caddy.Replacer)
	if !ok {
		return "", "", caddyhttp.Error(http.StatusInternalServerError, errors.New("mercure_stream requires the Caddy replacer"))
	}
	topic, _ := repl.GetString("http.intercept.header.Mercure-Stream")
	token, _ := repl.GetString("http.intercept.header.Mercure-Stream-Token")
	for _, key := range []string{
		"Mercure-Stream", "Mercure-Stream-Token", "Content-Length", "Content-Type", "Content-Encoding", "Content-Range",
		"Content-Disposition", "Content-Digest", "Repr-Digest", "Digest", "ETag", "Last-Modified", "Transfer-Encoding", "Trailer",
	} {
		w.Header().Del(key)
	}
	if topic == "" || topic == "*" || len(topic) > maxTopicLength || strings.ContainsAny(topic, "\r\n") || token == "" || strings.ContainsAny(token, "\r\n") {
		return "", "", caddyhttp.Error(http.StatusBadGateway, errors.New("invalid stream delegation"))
	}

	return topic, token, nil
}

// subscribe opens the hub stream with the application's token only; the client's credentials never cross.
func (h *Handler) subscribe(ctx context.Context, topic, token string) (*http.Response, error) {
	hub, err := url.Parse(h.HubURL)
	if err != nil {
		return nil, err
	}
	hub.RawQuery = url.Values{"match": {topic}}.Encode()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, hub.String(), nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "text/event-stream")
	req.Header.Set("Authorization", "Bearer "+token)
	response, err := h.client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("hub subscription failed: %w", err)
	}
	mediaType, _, _ := mime.ParseMediaType(response.Header.Get("Content-Type"))
	if response.StatusCode != http.StatusOK || mediaType != "text/event-stream" {
		_ = response.Body.Close()

		return nil, fmt.Errorf("hub rejected subscription with status %d and content type %q", response.StatusCode, mediaType)
	}

	return response, nil
}

func (h *Handler) lifecycle(ctx context.Context, topic, state string) error {
	if h.LifecycleURL == "" {
		return nil
	}
	ctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	body, err := json.Marshal(map[string]string{"topic": topic, "state": state})
	if err != nil {
		return err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, h.LifecycleURL, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", "Bearer "+h.LifecycleToken)
	response, err := h.client.Do(req)
	if err != nil {
		return err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusNoContent {
		return fmt.Errorf("lifecycle callback answered %d", response.StatusCode)
	}

	return nil
}

// watchIdle abandons a silent hub before the global timeout; a zero idle disables the watch.
func watchIdle(body io.Reader, idle time.Duration, abort context.CancelCauseFunc) (io.Reader, func()) {
	if idle <= 0 {
		return body, func() {}
	}
	timer := time.AfterFunc(idle, func() { abort(errHubIdle) })

	return &activityReader{Reader: body, touch: func() { timer.Reset(idle) }}, func() { timer.Stop() }
}

// activityReader resets the idle timer whenever the hub sends bytes.
type activityReader struct {
	io.Reader

	touch func()
}

func (r *activityReader) Read(p []byte) (int, error) {
	n, err := r.Reader.Read(p)
	if n > 0 {
		r.touch()
	}

	return n, err
}

// copyEvents preserves SSE frames and consumes the application's terminal event.
func copyEvents(w io.Writer, r io.Reader, endEvent string, flush func() error) (bool, error) {
	scanner := bufio.NewScanner(r)
	scanner.Buffer(make([]byte, 4096), maxFrameSize)
	scanner.Split(splitEventLines)
	var frame bytes.Buffer
	event := ""
	first := true
	for scanner.Scan() {
		line := scanner.Text()
		if first {
			line = strings.TrimPrefix(line, "\ufeff")
			first = false
		}
		// Flush heartbeats even when the hub sends no following blank line.
		if strings.HasPrefix(line, ":") {
			if _, err := io.WriteString(w, line+"\n"); err != nil {
				return false, err
			}
			if err := flush(); err != nil {
				return false, err
			}

			continue
		}
		if line == "" {
			if event == endEvent {
				return true, nil
			}
			if _, err := w.Write(append(frame.Bytes(), '\n')); err != nil {
				return false, err
			}
			if err := flush(); err != nil {
				return false, err
			}
			frame.Reset()
			event = ""

			continue
		}
		if frame.Len()+len(line) > maxFrameSize {
			return false, errors.New("SSE frame exceeds 1 MiB")
		}
		frame.WriteString(line)
		frame.WriteByte('\n')
		if field, value, ok := strings.Cut(line, ":"); field == "event" {
			if !ok {
				value = ""
			}
			event = strings.TrimPrefix(value, " ")
		}
	}

	return false, scanner.Err()
}

func splitEventLines(data []byte, atEOF bool) (int, []byte, error) {
	for i, b := range data {
		if b == '\n' {
			return i + 1, data[:i], nil
		}
		if b == '\r' {
			if i+1 == len(data) && !atEOF {
				return 0, nil, nil
			}
			if i+1 < len(data) && data[i+1] == '\n' {
				return i + 2, data[:i], nil
			}

			return i + 1, data[:i], nil
		}
	}
	if atEOF && len(data) > 0 {
		return len(data), data, nil
	}

	return 0, nil, nil
}

var (
	_ caddy.Provisioner           = (*Handler)(nil)
	_ caddyfile.Unmarshaler       = (*Handler)(nil)
	_ caddyhttp.MiddlewareHandler = (*Handler)(nil)
)
