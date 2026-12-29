#!/usr/bin/env node

/**
 * Eval Benchmark Runner
 *
 * Runs evaluation tasks against OpenCode CLI with multiple models (via GitHub Copilot),
 * collecting structured results + gateway NDJSON logs.
 *
 * Usage:
 *   node eval/run.mjs                                              # All tasks, all models, k=1
 *   node eval/run.mjs --model=github-copilot/gpt-5-mini           # Single model
 *   node eval/run.mjs --task T1.1              # Single task
 *   node eval/run.mjs --tier 1                 # Single tier
 *   node eval/run.mjs --tier 6 --producer orders   # Tier 6 tasks of one third-party API (condition C or B)
 *   node eval/run.mjs --probe                  # Tool schema overhead probe (M6), not a task
 *   node eval/run.mjs --runs 5                 # k=5 repetitions
 *   node eval/run.mjs --timeout 180000         # 3min timeout per task
 *   node eval/run.mjs --condition B            # OpenAPI static condition
 *   node eval/run.mjs --condition C            # Hydra gateway, static two-tool mode
 *   node eval/run.mjs --condition G            # Hydra gateway, MCP groups (OpenCode fork)
 *   node eval/run.mjs --condition TS           # Hydra gateway, every typed tool, OpenCode 2.x tool search (Code Mode)
 *   node eval/run.mjs --condition F2           # same OpenCode 2.x with Code Mode off (tools listed flat)
 *   node eval/run.mjs --condition CF           # draft: every typed tool, Claude Code, tool search off
 *   node eval/run.mjs --condition CTS          # draft: every typed tool, Claude Code tool search (ToolSearch)
 *   node eval/run.mjs --condition CG           # draft: groups through Claude Code (eval/groups-shim), tool search off
 *                                              # (gateway must run with MCP_LEGACY_DISCOVERY_MODE=static)
 */

import { execFileSync, spawnSync } from 'node:child_process';
import { readFileSync, writeFileSync, mkdirSync, readdirSync, statSync, rmSync, existsSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';

import { selectTasks } from './tasks.mjs';
import { evaluateGoal, gradeRun, snapshotUpstream } from './grade.mjs';
import { Guard } from './guard.mjs';
import {
  PROJECT_ROOT, EVAL_LOG_DIR, RESULTS_DIR,
  MCP_CACHE_DIR, MODELS, GATEWAY_CLIENT_SLUG,
  TEST_HYDRA_DIR, TEST_HYDRA_GROUPS_DIR, TEST_HYDRA_GROUPS_SEARCH_DIR, TEST_HYDRA_TOOLSEARCH_DIR, TEST_HYDRA_FLAT2_DIR, TEST_OPENAPI_DIR, modelSlug,
  TEST_CLAUDE_DIR, CLAUDE_MODELS,
  DEMO_COMPOSE_ARGS, DEMO_BASE_URL, GATEWAY_MCP_URL, SYSTEM_PROMPTS, EVAL_RESET_URL, EVAL_RESET_CMD,
} from './config.mjs';
import { PRODUCERS } from './producers.mjs';
import { postReset, runResetCommand } from './reset.mjs';
import { runTask } from './adapters/opencode.mjs';
import { runTask as runClaudeTask, clientSlug as CLAUDE_CLIENT_SLUG } from './adapters/claude.mjs';

const CLAUDE_CONDITIONS = ['CF', 'CTS', 'CG'];

// ─── CLI argument parsing ───────────────────────────────────────────────────

function parseArgs() {
  const args = process.argv.slice(2);
  const opts = {
    model: null,    // null = all models
    task: null,     // null = all
    tier: null,     // null = all
    producer: null, // third-party API whose tasks run, the others are skipped
    runs: 1,
    timeoutMs: 120_000,
    dryRun: false,
    skipReset: false,
    skipExisting: false,
    probe: false,
    systemPrompt: undefined, // path, or 'none'; undefined = the condition's default
    condition: 'A', // A = Hydra gateway (dynamic tools), B = OpenAPI static, C = Hydra gateway (static tools), G = Hydra gateway (groups)
  };

  for (let i = 0; i < args.length; i++) {
    // Support --key=value syntax
    let key = args[i], val;
    if (key.includes('=')) {
      [key, ...val] = key.split('=');
      val = val.join('='); // rejoin in case value contains =
    }
    switch (key) {
      case '--model': opts.model = val ?? args[++i]; break;
      case '--task': opts.task = val ?? args[++i]; break;
      case '--tier': opts.tier = parseInt(val ?? args[++i], 10); break;
      case '--producer': opts.producer = val ?? args[++i]; break;
      case '--runs': opts.runs = parseInt(val ?? args[++i], 10); break;
      case '--timeout': opts.timeoutMs = parseInt(val ?? args[++i], 10); break;
      case '--dry-run': opts.dryRun = true; break;
      case '--skip-reset': opts.skipReset = true; break;
      case '--skip-existing': opts.skipExisting = true; break;
      case '--probe': opts.probe = true; break;
      case '--system-prompt': opts.systemPrompt = val ?? args[++i]; break;
      case '--condition': {
        const v = (val ?? args[++i])?.toUpperCase();
        if (!['A', 'B', 'C', 'F', 'G', 'GS', 'TS', 'F2', ...CLAUDE_CONDITIONS].includes(v)) {
          console.error('--condition must be A (Hydra gateway), B (OpenAPI static), C (Hydra gateway, static tools), F (Hydra gateway, every typed tool listed), G (Hydra gateway, groups) GS (Hydra gateway, groups found by search), TS (condition F through OpenCode tool search), F2 (condition F on OpenCode 2.x), CF (condition F on Claude Code), CTS (condition F through Claude Code tool search) or CG (condition G on Claude Code)');
          process.exit(1);
        }
        opts.condition = v;
        break;
      }
      default:
        console.error(`Unknown argument: ${args[i]}`);
        process.exit(1);
    }
  }

  return opts;
}

// ─── Model selection ─────────────────────────────────────────────────────────

function selectModels(modelFilter, available) {
  if (!modelFilter) return available;

  const match = available.find(m => m === modelFilter);
  if (!match) {
    console.error(`Unknown model: ${modelFilter}`);
    console.error(`Available:\n${available.map(m => '  ' + m).join('\n')}`);
    process.exit(1);
  }
  return [match];
}

// ─── Fixture reset ──────────────────────────────────────────────────────────

// Infrastructure, not a model failure: the batch stops and the caller sees a non-zero exit.
function abort(reason) {
  console.log(`\nABORT: ${reason}`);
  process.exit(3);
}

async function resetFixtures() {
  console.log('  [fixtures] Resetting database...');
  if (EVAL_RESET_CMD) {
    try {
      runResetCommand(EVAL_RESET_CMD);
    } catch (err) {
      abort(err.message);
    }
    return;
  }
  try {
    if (EVAL_RESET_URL) {
      await postReset(EVAL_RESET_URL);
      return;
    }
    execFileSync('docker', [
      'compose', ...DEMO_COMPOSE_ARGS,
      'exec',
      '-e', 'FIXTURES_SEED=42',
      '-e', 'FOUNDRY_FAKER_SEED=42',
      '-e', 'FIXTURES_BOOK_LIMIT=75',
      'php', 'bin/console', 'doctrine:fixtures:load', '--no-interaction',
    ], { timeout: 60_000, stdio: 'pipe' });
  } catch (err) {
    console.error(`  [fixtures] Reset failed: ${err.stderr?.toString() || err.message}`);
    throw err;
  }
}

function clearMcpSessionCache() {
  if (existsSync(MCP_CACHE_DIR)) {
    try {
      const files = readdirSync(MCP_CACHE_DIR);
      for (const f of files) {
        rmSync(join(MCP_CACHE_DIR, f), { recursive: true, force: true });
      }
      console.log(`  [cache] Cleared ${files.length} MCP session files`);
    } catch {
      // Non-critical
    }
  }
}

// ─── Gateway NDJSON log matching ────────────────────────────────────────────

function findNdjsonLog(preRunTimestamp, clientSlug) {
  if (!existsSync(EVAL_LOG_DIR)) return null;

  const candidates = readdirSync(EVAL_LOG_DIR)
    .filter(f => f.endsWith('.ndjson') && f.startsWith(clientSlug + '_'))
    .map(f => ({
      name: f,
      path: join(EVAL_LOG_DIR, f),
      mtime: statSync(join(EVAL_LOG_DIR, f)).mtimeMs,
    }))
    .filter(f => f.mtime >= preRunTimestamp)
    .sort((a, b) => b.mtime - a.mtime);

  if (candidates.length === 0) return null;
  return candidates[0].path;
}

// ─── NDJSON metrics extraction ──────────────────────────────────────────────

function extractGatewayMetrics(ndjsonPath) {
  if (!ndjsonPath || !existsSync(ndjsonPath)) {
    return {
      toolCallCount: 0,
      toolCalls: [],
      errorCount: 0,
      toolListSnapshots: [],
      discoveredTools: [],
    };
  }

  const content = readFileSync(ndjsonPath, 'utf-8');
  const lines = content.trim().split('\n').filter(Boolean);

  const toolCalls = [];
  const errors = [];
  const toolListSnapshots = [];
  const discoveredToolSet = new Set();

  for (const line of lines) {
    let entry;
    try { entry = JSON.parse(line); } catch { continue; }

    if (entry.direction === 'in' && entry.method === 'tools/call') {
      toolCalls.push({
        tool: entry.tool,
        args: entry.arguments || {},
      });
    }

    if (entry.direction === 'out' && entry.method === 'tools/list') {
      toolListSnapshots.push(entry.tool_count || 0);
      if (entry.tool_names) {
        for (const t of entry.tool_names) discoveredToolSet.add(t);
      }
    }

    if (entry.direction === 'error' || entry.is_error === true) {
      errors.push({
        method: entry.method,
        tool: entry.tool || null,
        message: entry.error_message || null,
      });
    }
  }

  return {
    toolCallCount: toolCalls.length,
    toolCalls,
    errorCount: errors.length,
    toolListSnapshots,
    discoveredTools: [...discoveredToolSet],
  };
}

// ─── Result persistence ─────────────────────────────────────────────────────

function saveResult(result, condSuffix) {
  mkdirSync(RESULTS_DIR, { recursive: true });
  const slug = result.modelSlug.replace(/\//g, '_');
  const filename = `${result.taskId}_${condSuffix}_${slug}_${result.run}.json`;
  const path = join(RESULTS_DIR, filename);
  writeFileSync(path, JSON.stringify(result, null, 2));
  return path;
}

// ─── Gateway mode preflight ─────────────────────────────────────────────────

const MCP_PROTOCOL_VERSION = '2025-06-18';
const GROUPS_EXTENSION = 'io.modelcontextprotocol/groups';

function parseMcpBody(body) {
  const trimmed = body.trim();
  if (trimmed.startsWith('{')) return JSON.parse(trimmed);
  for (const line of trimmed.split(/\r?\n/)) {
    if (line.startsWith('data:')) {
      const payload = line.slice(5).trim();
      if (payload.startsWith('{')) return JSON.parse(payload);
    }
  }
  throw new Error(`unparseable MCP response: ${trimmed.slice(0, 200)}`);
}

function postMcp(payload, extraHeaders = []) {
  const proc = spawnSync('curl', [
    '-sk', '-i', '-X', 'POST', GATEWAY_MCP_URL,
    '-H', 'Content-Type: application/json',
    '-H', 'Accept: application/json, text/event-stream',
    ...extraHeaders.flatMap(h => ['-H', h]),
    '--data', JSON.stringify(payload),
  ], { timeout: 60_000, encoding: 'utf-8' });

  if (proc.error || proc.status !== 0 || !proc.stdout) {
    throw new Error(proc.error?.message || `curl exited with ${proc.status}`);
  }

  const parts = proc.stdout.split(/\r?\n\r?\n/);
  let idx = 0;
  while (idx < parts.length - 1 && /^HTTP\/[\d.]+ 1\d\d/.test(parts[idx])) idx++;
  const head = parts[idx];
  const body = parts.slice(idx + 1).join('\n\n');
  const sessionId = head.match(/^mcp-session-id:\s*(\S+)/im)?.[1] ?? null;
  return { sessionId, message: parseMcpBody(body) };
}

function preflightGatewayMode(condition) {
  const expectStatic = condition === 'C';
  const groups = condition === 'G' || condition === 'GS' || condition === 'CG';
  let toolNames;
  let logged;
  try {
    const init = postMcp({
      jsonrpc: '2.0',
      id: 1,
      method: 'initialize',
      params: {
        protocolVersion: MCP_PROTOCOL_VERSION,
        capabilities: groups ? { extensions: { [GROUPS_EXTENSION]: {} } } : {},
        clientInfo: { name: 'eval-preflight', version: '1.0' },
      },
    });
    if (!init.sessionId) throw new Error('initialize response carried no Mcp-Session-Id header');
    if (groups && !init.message?.result?.capabilities?.extensions?.[GROUPS_EXTENSION]) {
      throw new Error(`the gateway does not advertise ${GROUPS_EXTENSION}`);
    }

    const list = postMcp(
      { jsonrpc: '2.0', id: 2, method: 'tools/list' },
      [`Mcp-Session-Id: ${init.sessionId}`, `MCP-Protocol-Version: ${MCP_PROTOCOL_VERSION}`],
    );
    toolNames = (list.message?.result?.tools ?? []).map(t => t.name);
    logged = existsSync(join(EVAL_LOG_DIR, `eval-preflight_${init.sessionId}.ndjson`));
  } catch (err) {
    console.error(`Gateway preflight failed: cannot query ${GATEWAY_MCP_URL} (${err.message})`);
    console.error('Start the gateway from the repo root with MCP_EVAL_LOG=1 docker compose up -d.');
    process.exit(1);
  }

  if (!logged) {
    console.error(`The gateway does not log MCP traffic to ${relative(PROJECT_ROOT, EVAL_LOG_DIR)}: no run could be graded.`);
    console.error('Fix, from the repo root: MCP_EVAL_LOG=1 docker compose up -d');
    process.exit(1);
  }

  if (groups) {
    if (toolNames.join() !== 'read_api_resource') {
      console.error(`Gateway mode mismatch: condition ${condition} needs read_api_resource alone in tools/list (tools: ${toolNames.join(', ') || 'none'}).`);
      process.exit(1);
    }
    console.log('Gateway mode OK: groups (tools: read_api_resource)\n');
    return;
  }

  if (condition === 'F' || condition === 'TS' || condition === 'F2' || CLAUDE_CONDITIONS.includes(condition)) {
    if (toolNames.length < 2 || toolNames.includes('invoke_api_operation')) {
      console.error(`Gateway mode mismatch: condition ${condition} needs every typed tool in tools/list (tools: ${toolNames.join(', ') || 'none'}).`);
      console.error('Fix, from the repo root: MCP_EVAL_LOG=1 MCP_LEGACY_DISCOVERY_MODE=flat docker compose up -d');
      process.exit(1);
    }
    console.log(`Gateway mode OK: flat (${toolNames.length} tools)\n`);
    return;
  }

  const isStatic = toolNames.includes('invoke_api_operation');
  if (isStatic !== expectStatic) {
    const running = isStatic ? 'static' : 'dynamic';
    const wanted = expectStatic ? 'static' : 'dynamic';
    console.error(`Gateway mode mismatch: condition ${condition} needs ${wanted} discovery but the running gateway is ${running} (tools: ${toolNames.join(', ') || 'none'}).`);
    console.error(`Fix, from the repo root: MCP_EVAL_LOG=1 MCP_LEGACY_DISCOVERY_MODE=${wanted} docker compose up -d`);
    process.exit(1);
  }
  console.log(`Gateway mode OK: ${expectStatic ? 'static' : 'dynamic'} (tools: ${toolNames.join(', ')})\n`);
}

// ─── Main ───────────────────────────────────────────────────────────────────

async function main() {
  const opts = parseArgs();

  const usesGateway = opts.condition !== 'B';
  const conditionLabel = {
    A: 'A (Hydra gateway)',
    B: 'B (OpenAPI static)',
    C: 'C (Hydra gateway, static tools)',
    F: 'F (Hydra gateway, every typed tool listed)',
    G: 'G (Hydra gateway, groups)',
    GS: 'GS (Hydra gateway, groups found by search)',
    TS: 'TS (Hydra gateway, every typed tool listed, OpenCode tool search)',
    F2: 'F2 (Hydra gateway, every typed tool listed, OpenCode 2.x)',
    CF: 'CF (Hydra gateway, every typed tool listed, Claude Code, tool search off)',
    CTS: 'CTS (Hydra gateway, every typed tool listed, Claude Code tool search)',
    CG: 'CG (Hydra gateway, groups, Claude Code through the groups shim, tool search off)',
  }[opts.condition];
  const claude = CLAUDE_CONDITIONS.includes(opts.condition);
  const cwd = { A: TEST_HYDRA_DIR, B: TEST_OPENAPI_DIR, C: TEST_HYDRA_DIR, F: TEST_HYDRA_DIR, G: TEST_HYDRA_GROUPS_DIR, GS: TEST_HYDRA_GROUPS_SEARCH_DIR, TS: TEST_HYDRA_TOOLSEARCH_DIR, F2: TEST_HYDRA_FLAT2_DIR, CF: TEST_CLAUDE_DIR, CTS: TEST_CLAUDE_DIR, CG: TEST_CLAUDE_DIR }[opts.condition];
  const systemPromptFile = opts.systemPrompt === 'none' ? null : opts.systemPrompt ? resolve(opts.systemPrompt) : SYSTEM_PROMPTS[opts.condition] ?? null;
  const systemPrompt = systemPromptFile ? readFileSync(systemPromptFile, 'utf-8') : '';

  // Filter tasks
  let tasks, skipped;
  try {
    ({ tasks, skipped } = selectTasks(opts));
  } catch (err) {
    console.error(err.message);
    process.exit(1);
  }

  if (tasks.length === 0 && skipped.length > 0) {
    console.log(`Nothing to run: ${skipped.join(', ')} not for producer ${opts.producer}`);
    return;
  }

  if (tasks.length === 0) {
    console.error('No tasks match the filter criteria');
    process.exit(1);
  }

  // Select models
  const models = selectModels(opts.model, claude ? CLAUDE_MODELS : MODELS);

  console.log(`\n=== Eval Benchmark Runner ===`);
  console.log(`Condition: ${conditionLabel}`);
  console.log(`CWD: ${cwd}`);
  console.log(`Tasks: ${tasks.length}, Models: ${models.map(m => modelSlug(m)).join(', ')}, Runs: ${opts.runs}`);
  console.log(`Timeout: ${opts.timeoutMs}ms, Dry run: ${opts.dryRun}\n`);

  if (opts.dryRun) {
    for (const model of models) {
      for (const task of tasks) {
        for (let run = 1; run <= opts.runs; run++) {
          console.log(`  [dry-run] ${modelSlug(model)} | ${task.id} | run ${run} | "${task.prompt.slice(0, 60)}..."`);
        }
      }
    }
    return;
  }

  if (usesGateway) preflightGatewayMode(opts.condition);

  mkdirSync(RESULTS_DIR, { recursive: true });

  const summary = { total: 0, pass: 0, fail: 0, manual: 0, error: 0 };
  const guard = new Guard({ codeMode: opts.condition === 'TS', toolSearch: opts.condition === 'CTS' });

  for (const model of models) {
    const slug = modelSlug(model);
    console.log(`\n--- Model: ${slug} (${model}) ---`);

    for (const task of tasks) {
      for (let run = 1; run <= opts.runs; run++) {
        const resultFile = join(RESULTS_DIR, `${task.id}_${opts.condition.toLowerCase()}_${slug.replace(/\//g, '_')}_${run}.json`);
        if (opts.skipExisting && existsSync(resultFile)) {
          continue;
        }

        console.log(`\n[${slug}] Task ${task.id} (Tier ${task.tier}) — run ${run}/${opts.runs}`);
        console.log(`  Prompt: "${task.prompt}"`);

        summary.total++;

        // 1. Reset fixtures + clear MCP cache
        if (!opts.skipReset) {
          try {
            await resetFixtures();
            clearMcpSessionCache();
          } catch (err) {
            console.error(`  SKIP — fixture reset failed: ${err.message}`);
            summary.error++;
            continue;
          }
        }

        const upstreamState = task.producer ? {} : undefined;
        if (upstreamState) {
          try {
            upstreamState.before = snapshotUpstream(task.producer);
          } catch (err) {
            abort(`cannot read the ${task.producer} state before the run: ${err.message}`);
          }
        }

        // 2. Record pre-run timestamp
        const preRunTimestamp = Date.now();

        // 3. Run OpenCode with this model
        console.log(`  Running ${claude ? 'claude' : 'opencode'} --model ${model}...`);
        let cliResult;
        try {
          cliResult = claude
            ? await runClaudeTask(task.prompt, systemPrompt, { timeoutMs: opts.timeoutMs, cwd, model, mcpUrl: GATEWAY_MCP_URL, toolSearch: opts.condition === 'CTS', groups: opts.condition === 'CG' })
            : await runTask(task.prompt, systemPrompt, {
              timeoutMs: opts.timeoutMs,
              cwd,
              model,
            });
        } catch (err) {
          console.error(`  ERROR — CLI execution failed: ${err.message}`);
          summary.error++;
          continue;
        }

        console.log(`  Duration: ${(cliResult.durationMs / 1000).toFixed(1)}s, Exit: ${cliResult.exitCode}${cliResult.timedOut ? ' (TIMEOUT)' : ''}`);

        if (cliResult.stderr) {
          console.log(`  stderr: ${cliResult.stderr.slice(0, 300)}`);
        }

        // 4. Find gateway NDJSON log (gateway conditions A and C)
        let ndjsonPath = null;
        if (usesGateway) {
          ndjsonPath = findNdjsonLog(preRunTimestamp, claude ? CLAUDE_CLIENT_SLUG : GATEWAY_CLIENT_SLUG);
          if (ndjsonPath) {
            console.log(`  Gateway log: ${ndjsonPath.replace(PROJECT_ROOT + '/', '')}`);
          } else {
            console.log('  Gateway log: NOT FOUND');
          }
        }

        // 5. Extract gateway metrics
        const gatewayMetrics = extractGatewayMetrics(ndjsonPath);
        if (usesGateway) {
          console.log(`  Tool calls: ${gatewayMetrics.toolCallCount}, Errors: ${gatewayMetrics.errorCount}, Tools discovered: [${gatewayMetrics.discoveredTools.join(', ')}]`);
        }

        let upstreamError = null;
        if (upstreamState) {
          try {
            upstreamState.after = snapshotUpstream(task.producer, Object.keys(upstreamState.before));
          } catch (err) {
            upstreamError = `cannot read the ${task.producer} state after the run: ${err.message}`;
          }
        }

        // 6. Evaluate goal
        const { goalResult, writesResult, callStats } = gradeRun(task, {
          goalOnly: evaluateGoal(task.goal, cliResult.response, { upstreamState }),
          response: cliResult.response,
          exitCode: cliResult.exitCode,
          timedOut: cliResult.timedOut,
          clientToolCalls: cliResult.clientToolCalls,
        });
        const passLabel = goalResult.pass === true ? 'PASS' : goalResult.pass === false ? 'FAIL' : 'MANUAL';
        console.log(`  Result: ${passLabel} — ${goalResult.detail}`);

        if (goalResult.pass === true) summary.pass++;
        else if (goalResult.pass === false) summary.fail++;
        else summary.manual++;

        // 7. Response preview
        const preview = (cliResult.response || '').slice(0, 200).replace(/\n/g, ' ');
        console.log(`  Response: ${preview}${cliResult.response?.length > 200 ? '...' : ''}`);

        // 8. Save result
        const condSuffix = opts.condition.toLowerCase();
        const resultObj = {
          taskId: task.id,
          tier: task.tier,
          producer: task.producer,
          condition: opts.condition,
          modelSlug: slug,
          model,
          run,
          timestamp: new Date().toISOString(),
          prompt: task.prompt,
          systemPromptFile: systemPromptFile && relative(PROJECT_ROOT, systemPromptFile),
          response: cliResult.response,
          rawOutput: cliResult.raw,
          sessionId: cliResult.sessionId,
          usage: cliResult.usage,
          durationMs: cliResult.durationMs,
          exitCode: cliResult.exitCode,
          timedOut: cliResult.timedOut,
          isNegativeCapability: task.negativeCapability,
          goalResult,
          writesResult,
          callStats,
          upstreamState,
          gatewayLog: ndjsonPath ? ndjsonPath.replace(PROJECT_ROOT + '/', '') : null,
          clientToolCalls: cliResult.clientToolCalls,
          executeScripts: cliResult.executeScripts,
          clientStatus: cliResult.status,
          numTurns: cliResult.numTurns,
          offeredTools: cliResult.offeredTools,
          mcpServers: cliResult.mcpServers,
          extraResources: Number(process.env.EVAL_EXTRA_RESOURCES ?? 0),
          gatewayMetrics,
          stderr: cliResult.stderr || null,
        };

        console.log(`  Saved: ${saveResult(resultObj, condSuffix)}`);

        const abortReasons = guard.check(resultObj, PRODUCERS[task.producer]);
        if (upstreamError) abortReasons.push(upstreamError);
        if (abortReasons.length > 0) abort(abortReasons.join('; '));
      }
    }
  }

  // Summary
  console.log(`\n=== Summary ===`);
  console.log(`Total: ${summary.total}, Pass: ${summary.pass}, Fail: ${summary.fail}, Manual: ${summary.manual}, Error: ${summary.error}`);
  if (summary.total > 0) {
    const autoTotal = summary.pass + summary.fail;
    if (autoTotal > 0) {
      console.log(`Auto-evaluated pass rate: ${(summary.pass / autoTotal * 100).toFixed(1)}%`);
    }
  }
}

main().catch(err => {
  console.error('Fatal error:', err);
  process.exit(1);
});
