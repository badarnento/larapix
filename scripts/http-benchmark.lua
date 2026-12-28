-- Run wrk separately for each endpoint. Set BENCH_BEARER only for /auth/me.
local token = os.getenv("BENCH_BEARER")
if token then wrk.headers["Authorization"] = "Bearer " .. token end

local threads = {}
function setup(thread)
    table.insert(threads, thread)
end

function init()
    unexpected = 0
end

function response(status)
    if status ~= 200 then unexpected = unexpected + 1 end
end

function done(summary, latency)
    local bad = 0
    for _, thread in ipairs(threads) do
        bad = bad + thread:get("unexpected")
    end
    local e = summary.errors
    io.write(string.format(
        "responses=%d unexpected=%d rps=%.1f p50_ms=%.3f p95_ms=%.3f p99_ms=%.3f http_error_pct=%.2f connect_errors=%d read_errors=%d write_errors=%d timeouts=%d\n",
        summary.requests, bad, summary.requests * 1e6 / summary.duration,
        latency:percentile(50)/1000, latency:percentile(95)/1000, latency:percentile(99)/1000,
        100 * bad / math.max(summary.requests, 1), e.connect, e.read, e.write, e.timeout))
end
