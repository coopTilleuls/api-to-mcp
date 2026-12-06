// Listeners of subscriptions/listen streams, a trigger of resource changes and tools/list calls, timed from one clock.
package main

import (
	"bufio"
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net"
	"net/http"
	"os"
	"sort"
	"strconv"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

const protocol = "2026-07-28"

var (
	baseURL      = env("BASE_URL", "http://127.0.0.1:3190")
	hostHeader   = env("HOST_HEADER", "localhost")
	token        = env("TRIGGER_TOKEN", "bench-change-token")
	listeners    = envInt("LISTENERS", 1)
	resources    = envInt("RESOURCES", 1)
	openOver     = envDuration("OPEN_OVER", 3*time.Second)
	settle       = envDuration("SETTLE", 8*time.Second)
	changes      = envInt("CHANGES", 12)
	changeRate   = envFloat("CHANGE_RATE", 1)
	callRate     = envFloat("CALL_RATE", 0)
	drain        = envDuration("DRAIN", 3*time.Second)
	reopen       = env("REOPEN", "1") == "1"
	client       = &http.Client{Transport: &http.Transport{MaxIdleConnsPerHost: 256, DialContext: (&net.Dialer{Timeout: 10 * time.Second}).DialContext}}
	stopping     atomic.Bool
	acknowledged atomic.Int64
)

type samples struct {
	sync.Mutex
	values []float64
}

func (s *samples) add(d time.Duration) {
	s.Lock()
	s.values = append(s.values, float64(d.Microseconds())/1000)
	s.Unlock()
}

func (s *samples) summary() map[string]any {
	s.Lock()
	defer s.Unlock()
	sort.Float64s(s.values)
	at := func(q float64) float64 {
		if len(s.values) == 0 {
			return 0
		}
		return s.values[int(float64(len(s.values)-1)*q)]
	}
	return map[string]any{"count": len(s.values), "p50_ms": at(0.5), "p95_ms": at(0.95), "p99_ms": at(0.99), "max_ms": at(1)}
}

// changeLog is what was triggered for one URI: the frame number n a listener gets since its acknowledgment answers trigger base+n.
type changeLog struct {
	sync.Mutex
	sent []time.Time
}

var (
	logs                                   []*changeLog
	openTime, delivery, triggerTime, calls samples
	openFailed, wrongAck, graceful, cut    atomic.Int64
	expected, callsFailed, triggerFailed   atomic.Int64
	published                              atomic.Int64
	unmatched, early                       atomic.Int64
)

func main() {
	logs = make([]*changeLog, resources)
	for i := range logs {
		logs[i] = &changeLog{}
	}

	var wg sync.WaitGroup
	for i := range listeners {
		wg.Add(1)
		go func() {
			defer wg.Done()
			time.Sleep(time.Duration(float64(openOver) * float64(i) / float64(listeners)))
			for n := 0; !stopping.Load(); n++ {
				listen(i, n)
				if !reopen {
					return
				}
			}
		}()
	}

	time.Sleep(settle)
	fmt.Fprintf(os.Stderr, "settled: %d of %d acknowledged\n", acknowledged.Load(), listeners)
	held := acknowledged.Load()

	var load sync.WaitGroup
	end := make(chan struct{})
	if callRate > 0 {
		load.Add(1)
		go func() {
			defer load.Done()
			tick := time.NewTicker(time.Duration(float64(time.Second) / callRate))
			defer tick.Stop()
			for n := 0; ; n++ {
				select {
				case <-end:
					return
				case <-tick.C:
					load.Add(1)
					go func() { defer load.Done(); call(n) }()
				}
			}
		}()
	}

	if changes > 0 {
		tick := time.NewTicker(time.Duration(float64(time.Second) / changeRate))
		for n := range changes {
			<-tick.C
			load.Add(1)
			go func() { defer load.Done(); trigger(n % resources) }()
		}
		tick.Stop()
	} else {
		time.Sleep(envDuration("HOLD", 30*time.Second))
	}
	time.Sleep(drain)
	close(end)
	load.Wait()
	stopping.Store(true)
	client.CloseIdleConnections()

	out, _ := json.Marshal(map[string]any{
		"listeners": listeners, "resources": resources, "changes": changes, "change_rate": changeRate, "call_rate": callRate,
		"held_before_load": held,
		"open":             merge(openTime.summary(), map[string]any{"failed": openFailed.Load(), "wrong_ack": wrongAck.Load()}),
		"streams_ended":    map[string]any{"with_result": graceful.Load(), "cut": cut.Load()},
		"delivery":         merge(delivery.summary(), map[string]any{"expected": expected.Load(), "unmatched": unmatched.Load(), "early": early.Load()}),
		"trigger":          merge(triggerTime.summary(), map[string]any{"failed": triggerFailed.Load(), "published": published.Load()}),
		"calls":            merge(calls.summary(), map[string]any{"failed": callsFailed.Load()}),
	})
	fmt.Println(string(out))
	os.Exit(0)
}

func uri(resource int) string { return "https://localhost/books/" + strconv.Itoa(resource) }

func post(path, method string, body any, bearer string) (*http.Response, error) {
	payload, _ := json.Marshal(body)
	req, _ := http.NewRequest(http.MethodPost, baseURL+path, bytes.NewReader(payload))
	req.Host = hostHeader
	req.Header.Set("Content-Type", "application/json")
	if method != "" {
		req.Header.Set("Accept", "application/json, text/event-stream")
		req.Header.Set("Mcp-Protocol-Version", protocol)
		req.Header.Set("Mcp-Method", method)
	}
	if bearer != "" {
		req.Header.Set("Authorization", "Bearer "+bearer)
	}
	return client.Do(req)
}

func rpc(method string, id any, params map[string]any) map[string]any {
	params["_meta"] = map[string]any{
		"io.modelcontextprotocol/protocolVersion":    protocol,
		"io.modelcontextprotocol/clientCapabilities": map[string]any{},
		"io.modelcontextprotocol/clientInfo":         map[string]any{"name": "loadgen", "version": "1.0"},
	}
	return map[string]any{"jsonrpc": "2.0", "id": id, "method": method, "params": params}
}

func listen(index, attempt int) {
	resource := index % resources
	id := fmt.Sprintf("%d-%d", index, attempt)
	start := time.Now()
	res, err := post("/mcp", "subscriptions/listen", rpc("subscriptions/listen", id, map[string]any{"notifications": map[string]any{"resourceSubscriptions": []string{uri(resource)}}}), "")
	if err != nil || res.StatusCode != http.StatusOK {
		if res != nil {
			io.Copy(io.Discard, res.Body)
			res.Body.Close()
		}
		if !stopping.Load() {
			openFailed.Add(1)
			time.Sleep(time.Second)
		}
		return
	}
	defer res.Body.Close()

	base, received, acked, ended := 0, 0, false, false
	scanner := bufio.NewScanner(res.Body)
	scanner.Buffer(make([]byte, 4096), 1<<20)
	for scanner.Scan() {
		data, ok := strings.CutPrefix(scanner.Text(), "data:")
		if !ok {
			continue
		}
		now := time.Now()
		var frame struct {
			ID     any    `json:"id"`
			Method string `json:"method"`
			Result any    `json:"result"`
			Params struct {
				Meta          map[string]any `json:"_meta"`
				URI           string         `json:"uri"`
				Notifications struct {
					ResourceSubscriptions []string `json:"resourceSubscriptions"`
				} `json:"notifications"`
			} `json:"params"`
		}
		if json.Unmarshal([]byte(data), &frame) != nil {
			continue
		}
		switch {
		case frame.Method == "notifications/subscriptions/acknowledged":
			openTime.add(now.Sub(start))
			acked = true
			acknowledged.Add(1)
			defer acknowledged.Add(-1)
			if frame.Params.Meta["io.modelcontextprotocol/subscriptionId"] != id || len(frame.Params.Notifications.ResourceSubscriptions) != 1 || frame.Params.Notifications.ResourceSubscriptions[0] != uri(resource) {
				wrongAck.Add(1)
			}
			logs[resource].Lock()
			base = len(logs[resource].sent)
			logs[resource].Unlock()
		case frame.Method == "notifications/resources/updated":
			if !acked || frame.Params.URI != uri(resource) || frame.Params.Meta["io.modelcontextprotocol/subscriptionId"] != id {
				unmatched.Add(1)
				continue
			}
			logs[resource].Lock()
			var sent time.Time
			if base+received < len(logs[resource].sent) {
				sent = logs[resource].sent[base+received]
			}
			logs[resource].Unlock()
			// A change triggered while this stream was opening can still reach it: it answers no trigger this stream counts.
			if sent.IsZero() || now.Before(sent) {
				early.Add(1)
				continue
			}
			received++
			delivery.add(now.Sub(sent))
		case frame.Result != nil && frame.ID == id:
			ended = true
		}
	}
	if stopping.Load() {
		return
	}
	switch {
	case !acked:
		openFailed.Add(1)
		time.Sleep(time.Second)
	case ended:
		graceful.Add(1)
	default:
		cut.Add(1)
	}
}

func trigger(resource int) {
	logs[resource].Lock()
	start := time.Now()
	logs[resource].sent = append(logs[resource].sent, start)
	logs[resource].Unlock()
	listening := 0
	for i := resource; i < listeners; i += resources {
		listening++
	}
	expected.Add(int64(listening))

	res, err := post("/_mercure-stream/resource-changed", "", map[string]string{"uri": uri(resource)}, token)
	if err != nil {
		triggerFailed.Add(1)
		return
	}
	defer res.Body.Close()
	var answer struct {
		Published *int64 `json:"published"`
	}
	body, _ := io.ReadAll(res.Body)
	if res.StatusCode != http.StatusOK || json.Unmarshal(body, &answer) != nil {
		triggerFailed.Add(1)
		return
	}
	triggerTime.add(time.Since(start))
	if answer.Published != nil {
		published.Add(*answer.Published)
	}
}

func call(n int) {
	start := time.Now()
	c := &http.Client{Transport: client.Transport, Timeout: 30 * time.Second}
	payload, _ := json.Marshal(rpc("tools/list", fmt.Sprintf("call-%d", n), map[string]any{}))
	req, _ := http.NewRequest(http.MethodPost, baseURL+"/mcp", bytes.NewReader(payload))
	req.Host = hostHeader
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json, text/event-stream")
	req.Header.Set("Mcp-Protocol-Version", protocol)
	req.Header.Set("Mcp-Method", "tools/list")
	res, err := c.Do(req)
	if err != nil {
		callsFailed.Add(1)
		return
	}
	_, err = io.Copy(io.Discard, res.Body)
	res.Body.Close()
	if err != nil || res.StatusCode != http.StatusOK {
		callsFailed.Add(1)
		return
	}
	calls.add(time.Since(start))
}

func merge(a, b map[string]any) map[string]any {
	for k, v := range b {
		a[k] = v
	}
	return a
}

func env(name, fallback string) string {
	if v := os.Getenv(name); v != "" {
		return v
	}
	return fallback
}

func envInt(name string, fallback int) int {
	if v, err := strconv.Atoi(os.Getenv(name)); err == nil {
		return v
	}
	return fallback
}

func envFloat(name string, fallback float64) float64 {
	if v, err := strconv.ParseFloat(os.Getenv(name), 64); err == nil {
		return v
	}
	return fallback
}

func envDuration(name string, fallback time.Duration) time.Duration {
	if v, err := time.ParseDuration(os.Getenv(name)); err == nil {
		return v
	}
	return fallback
}
