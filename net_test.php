<?php
// 檔名：net_test.php
// 目的：自架「網路測試」單檔網頁（含前端介面與後端 API），可測：延遲/抖動、下載/上傳速度、(近似)封包遺失。
// 平台：任何可執行 PHP 7.3+ 的網站（含 ASUSTOR / Synology / 一般主機）。
// 使用：直接把本檔丟到網站目錄，用瀏覽器開啟即可。

// ----------- API 區（以 ?api=xxx 觸發） -----------
if (isset($_GET['api'])) {
    $api = $_GET['api'];
    // 關閉一切緩衝，確保即時回傳
    @ini_set('zlib.output_compression', '0');
    @ini_set('output_buffering', '0');
    @ini_set('implicit_flush', '1');
    while (ob_get_level() > 0) { @ob_end_flush(); }
    @ob_implicit_flush(true);
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    if ($api === 'ping') {
        // 輕量 JSON 回應，供前端測 RTT
        header('Content-Type: application/json; charset=utf-8');
        $server_ts = microtime(true);
        echo json_encode(['ok'=>true, 'ts'=>$server_ts]);
        exit;
    }
    if ($api === 'down') {
        // 下載測速：串流輸出指定大小的資料（預設 8MB）
        $size = isset($_GET['size']) ? (int)$_GET['size'] : (8*1024*1024);
        if ($size < 1024) $size = 1024;
        if ($size > 200*1024*1024) $size = 200*1024*1024; // 安全上限 200MB
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: inline; filename="blob.bin"');
        header('Content-Length: '.$size);
        header('X-Accel-Buffering: no');
        @set_time_limit(0);
        $chunk = str_repeat("A", 8192);
        $sent = 0;
        while ($sent < $size) {
            $remain = $size - $sent;
            if ($remain >= 8192) {
                echo $chunk;
                $sent += 8192;
            } else {
                echo substr($chunk, 0, $remain);
                $sent += $remain;
            }
            // 嘗試立即推送
            if (function_exists('fastcgi_finish_request')) { /* no-op here */ }
            flush();
        }
        exit;
    }
    if ($api === 'upload') {
        // 上傳測速：讀取 POST 主體，但不保存；回傳讀取位元組數
        header('Content-Type: application/json; charset=utf-8');
        @set_time_limit(0);
        $in = fopen('php://input', 'rb');
        $bytes = 0;
        if ($in) {
            while (!feof($in)) {
                $buf = fread($in, 1024*64);
                if ($buf === false) break;
                $bytes += strlen($buf);
            }
            fclose($in);
        }
        echo json_encode(['ok'=>true, 'received'=>$bytes]);
        exit;
    }
    // 未知 API
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Unknown API";
    exit;
}
?>
<!doctype html>
<html lang="zh-Hant">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>網路測試（自架單檔）</title>
  <style>
    :root { --bg:#0f172a; --card:#111827; --muted:#94a3b8; --ok:#10b981; --warn:#f59e0b; --bad:#ef4444; --txt:#e5e7eb; }
    *{box-sizing:border-box} body{margin:0;font-family:system-ui,-apple-system,"Noto Sans TC",Segoe UI,Roboto; background:var(--bg); color:var(--txt);}
    .wrap{max-width:1100px;margin:32px auto;padding:0 16px}
    h1{font-size:24px;margin:0 0 16px}
    .grid{display:grid;grid-template-columns:1fr;gap:16px}
    @media(min-width:900px){ .grid{grid-template-columns:1.1fr .9fr} }
    .card{background:var(--card);border:1px solid #1f2937;border-radius:16px; padding:16px; box-shadow:0 4px 20px rgba(0,0,0,.25)}
    .row{display:grid;grid-template-columns:1fr 1fr; gap:12px}
    label{display:block;font-size:14px;color:var(--muted);margin-bottom:6px}
    input,select,button{width:100%;padding:10px 12px;border-radius:10px;border:1px solid #374151;background:#0b1220;color:var(--txt);}
    button{cursor:pointer;background:#1f2937;border-color:#374151}
    button.primary{background:#334155;border-color:#475569}
    button:disabled{opacity:.6;cursor:not-allowed}
    .muted{color:var(--muted);font-size:13px}
    .result{font-family:ui-monospace,Consolas,Monaco,monospace;background:#0b1220;border-radius:12px;padding:12px;white-space:pre-wrap}
    .kpi{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-top:10px}
    .kpi .box{background:#0b1220;border:1px solid #243041;border-radius:12px;padding:12px;text-align:center}
    .kpi .box h3{margin:4px 0 2px;font-size:20px}
    .kpi .box p{margin:0;color:var(--muted);font-size:12px}
    .ok{color:var(--ok)} .warn{color:var(--warn)} .bad{color:var(--bad)}
    .footer{margin-top:14px;color:var(--muted);font-size:12px}
    .flex{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
    .chip{padding:4px 8px;border:1px solid #2b3a52;background:#0b1220;border-radius:999px;font-size:12px;color:#cbd5e1}
    .hl{color:#93c5fd}
    .sep{height:1px;background:#1f2937;margin:16px 0}
  
    /* === Gauge modal (Google-speedtest-like) === */
    .gback{position:fixed;inset:0;background:rgba(0,0,0,.6);display:none;align-items:center;justify-content:center;z-index:9999}
    .gback.show{display:flex}
    .gauge{width:380px;background:#161a2b;border:1px solid #263047;border-radius:12px;box-shadow:0 12px 40px rgba(0,0,0,.4);}
    .ghead{display:flex;align-items:center;justify-content:space-between;padding:14px 16px;border-bottom:1px solid #263047}
    .gtitle{font-size:18px}
    .gclose{cursor:pointer;border:0;background:transparent;color:#cbd5e1;font-size:22px;line-height:1}
    .gbody{padding:16px 20px 20px}
    .gsvg{display:block;margin:0 auto}
    .gnum{font-size:56px;text-align:center;margin-top:-168px;position:relative}
    .gunit{display:block;font-size:13px;color:#94a3b8;margin-top:4px}
    .gstatus{text-align:center;color:#cbd5e1;margin:8px 0 4px 0;font-size:14px}
    .gbtns{display:flex;justify-content:flex-end;gap:12px;padding:12px 16px;border-top:1px solid #263047}
    .gbtn{padding:8px 14px;background:#263047;border:1px solid #334155;border-radius:8px;color:#e5e7eb;cursor:pointer}
    .gbtn.secondary{background:#1f2937}
    .gtrack{stroke:#222b43;stroke-width:16;fill:none;opacity:.9}
    .gbar{stroke:#7c3aed;stroke-linecap:round;stroke-width:16;fill:none;transform:rotate(-135deg);transform-origin:100px 100px}
    .gdot{fill:#7c3aed;transform:translate(-8px,-8px)}
    .footer{margin-top:14px;color:var(--muted);font-size:12px;display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .chip{display:inline-flex;align-items:center;padding:4px 8px;border:1px solid #2b3a52;background:#0b1220;border-radius:999px;font-size:12px;color:#cbd5e1;max-width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
    </style>
</head>
<body>
<div class="wrap">
  <div class="gback" id="gback">
    <div class="gauge">
      <div class="ghead"><div class="gtitle">網際網路速度測試</div><button class="gclose" id="gclose" aria-label="關閉">×</button></div>
      <div class="gbody">
        <svg class="gsvg" id="gsvg" viewBox="0 0 200 200" width="300" height="300" aria-hidden="true">
          <circle cx="100" cy="100" r="86" class="gtrack"/>
          <circle cx="100" cy="100" r="86" class="gbar" id="gbar" stroke-dasharray="0 999"/>
        </svg>
        <div class="gnum"><span id="gval">0.0</span><span class="gunit">百萬位元/秒</span></div>
        <div class="gstatus" id="gstage">待機</div>
      </div>
      <div class="gbtns">
        <button class="gbtn secondary" id="gbtnClose">關閉</button>
      </div>
    </div>
  </div>
  <h1>🌐 網路測試（自架單檔）</h1>
  <div class="grid">
    <div class="card">
      <div class="row">
        <div>
          <label>Ping 次數</label>
          <input id="pingCount" type="number" min="1" max="100" value="20" />
        </div>
        <div>
          <label>Ping 逾時（毫秒）</label>
          <input id="pingTimeout" type="number" min="100" max="20000" value="3000" />
        </div>
        <div>
          <label>下載測速資料大小（MB）</label>
          <input id="downMB" type="number" min="1" max="200" value="16" />
        </div>
        <div>
          <label>上傳測速資料大小（MB）</label>
          <input id="upMB" type="number" min="1" max="100" value="8" />
        </div>
      </div>
      <div class="flex" style="margin-top:12px">
        <button id="btnStart" class="primary">開始測試</button> <button id="btnGauge">儀表模式</button>
        <button id="btnStop">停止</button>
        <button id="btnExport">匯出 JSON</button>
        <span class="muted">提示：若上傳卡住，請把大小調小（受 <code>post_max_size</code>/<code>upload_max_filesize</code> 影響）。</span>
      </div>
      <div class="kpi">
        <div class="box"><h3 id="kpiLatency">—</h3><p>平均延遲（ms）</p></div>
        <div class="box"><h3 id="kpiJitter">—</h3><p>抖動（ms）</p></div>
        <div class="box"><h3 id="kpiDown">—</h3><p>下載速度（Mbps）</p></div>
        <div class="box"><h3 id="kpiUp">—</h3><p>上傳速度（Mbps）</p></div>
      </div>
      <div class="sep"></div>
      <div class="result" id="log">準備就緒。\n</div>
      <div class="footer">
        <span class="chip" id="netInfo">連線資訊：偵測中…</span>
        <span class="chip">瀏覽器：<span id="ua"></span></span>
        <span class="chip">時間：<span id="now"></span></span>
      </div>
    </div>
    <div class="card">
      <h3 style="margin-top:0">說明</h3>
      <ul>
        <li><span class="hl">延遲/抖動</span>：用 <code>fetch('?api=ping')</code> 多次量測 RTT；逾時視為近似遺失。</li>
        <li><span class="hl">下載速度</span>：串流下載 <code>?api=down&amp;size=…</code>，以讀取速率估算。</li>
        <li><span class="hl">上傳速度</span>：POST 隨機/零值資料至 <code>?api=upload</code>，伺服器僅讀取不保存。</li>
        <li>本頁全在你自己主機上跑，不依賴外站；適合 NAS/內網/實驗環境。</li>
      </ul>
      <p class="muted">注意：瀏覽器無法做 ICMP ping；此處為 HTTP RTT 近似值。結果會受瀏覽器限制、伺服器效能、PHP 設定影響。</p>
    </div>
  </div>
</div>
<script>
'use strict';
const $ = (id) => document.getElementById(id);
const log = (s) => { const t = $("log"); t.textContent += (typeof s === "string" ? s : JSON.stringify(s)) + "\n"; t.scrollTop = t.scrollHeight; };

$("ua").textContent = navigator.userAgent;
$("now").textContent = new Date().toLocaleString();
(function renderNetInfo(){
  const n = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
  if (!n) { $("netInfo").textContent = "連線資訊：瀏覽器未提供"; return; }
  const msg = ["連線資訊",
    n.effectiveType ? ("型態=" + n.effectiveType) : null,
    (typeof n.rtt === "number") ? ("rtt~" + n.rtt + "ms") : null,
    (typeof n.downlink === "number") ? ("downlink~" + n.downlink + "Mbps") : null
  ].filter(Boolean).join("：").replace("：：", "：");
  $("netInfo").textContent = msg;
})();

let stopFlag = false;
$("btnStop").onclick = () => { stopFlag = true; log("⏹ 已要求停止"); };
$("btnExport").onclick = () => {
  const blob = new Blob([JSON.stringify(window.__lastResult||{}, null, 2)], {type:"application/json"});
  const a = document.createElement("a"); a.href = URL.createObjectURL(blob);
  a.download = "net_test_result.json"; a.click();
};
$("btnStart").onclick = async () => {
  stopFlag = false;
  $("log").textContent = "";
  const cfg = {
    pings: Math.max(1, Math.min(100, parseInt($("pingCount").value || "20", 10))),
    timeout: Math.max(100, Math.min(20000, parseInt($("pingTimeout").value || "3000", 10))),
    downMB: Math.max(1, Math.min(200, parseInt($("downMB").value || "16", 10))),
    upMB: Math.max(1, Math.min(100, parseInt($("upMB").value || "8", 10)))
  };
  log("▶ 開始測試：" + JSON.stringify(cfg));

  try {
    const lat = await testLatency(cfg.pings, cfg.timeout);
    if (stopFlag) return;
    updateLatency(lat);

    const down = await testDownload(cfg.downMB);
    if (stopFlag) return;
    updateDown(down);

    const up = await testUpload(cfg.upMB);
    if (stopFlag) return;
    updateUp(up);

    window.__lastResult = { config: cfg, latency: lat, download: down, upload: up, at: new Date().toISOString() };
    log("✅ 全部完成");
  } catch (e) {
    log("❌ 測試中斷：" + (e && e.message ? e.message : e));
  }
};

function msFmt(ms){ return (Math.round(ms*10)/10).toFixed(1); }
function mbpsFmt(mbps){ return (Math.round(mbps*10)/10).toFixed(1); }
function avg(a){ return a.length ? a.reduce((x,y)=>x+y,0)/a.length : 0; }
function std(a){ if(a.length < 2) return 0; const m=avg(a); const v=a.reduce((s,x)=>s+(x-m)*(x-m),0)/(a.length-1); return Math.sqrt(v); }

async function testLatency(n, timeoutMs){
  log("— 延遲/抖動測試開始…");
  const times = [];
  let lost = 0;
  for (let i=0;i<n;i++){
    if (stopFlag) throw new Error("停止");
    const t0 = performance.now();
    let ok = false;
    try{
      const ctrl = new AbortController();
      const timer = setTimeout(()=>ctrl.abort(), timeoutMs);
      const res = await fetch("?api=ping&x="+Math.random(), {cache:"no-store", signal: ctrl.signal});
      clearTimeout(timer);
      if (!res.ok) throw new Error("HTTP "+res.status);
      await res.json();
      ok = true;
    }catch(err){
      lost++;
      log(`  ⚠ 第 ${i+1}/${n} 次：逾時/失敗 (${err && err.name ? err.name : "error"})`);
    }finally{
      const dt = performance.now() - t0;
      if (ok) { times.push(dt); log(`  ✓ 第 ${i+1}/${n} 次：${msFmt(dt)} ms`); }
    }
    await new Promise(r=>setTimeout(r, 120));
  }
  const jitter = std(times);
  const result = { avg: avg(times), min: Math.min(...times), max: Math.max(...times), jitter, count: n, ok: times.length, lost, lossRate: n? (lost/n):0, samples: times };
  log(`— 延遲平均：${msFmt(result.avg)} ms，抖動：${msFmt(result.jitter)} ms，遺失率：${(result.lossRate*100).toFixed(1)}%`);
  return result;
}

function updateLatency(lat){
  $("kpiLatency").textContent = isFinite(lat.avg) ? msFmt(lat.avg) : "—";
  $("kpiJitter").textContent  = isFinite(lat.jitter) ? msFmt(lat.jitter) : "—";
}

async function testDownload(mb){
  log("— 下載測速開始…（"+mb+" MB）");
  const bytes = mb*1024*1024;
  const t0 = performance.now();
  const res = await fetch("?api=down&size="+bytes+"&x="+Math.random(), {cache:"no-store"});
  if (!res.ok) throw new Error("下載 HTTP "+res.status);
  const reader = res.body.getReader();
  let got = 0;
  for(;;){
    if (stopFlag) throw new Error("停止");
    const {done, value} = await reader.read();
    if (done) break;
    got += value.byteLength;
  }
  const dt = (performance.now() - t0) / 1000;
  const mbps = (got*8/1e6)/dt;
  log(`— 下載完成：${(got/1e6).toFixed(2)} MB，耗時 ${dt.toFixed(2)} s → ${mbpsFmt(mbps)} Mbps`);
  return { bytes: got, seconds: dt, mbps };
}

function updateDown(d){
  $("kpiDown").textContent = isFinite(d.mbps) ? mbpsFmt(d.mbps) : "—";
}

async function testUpload(mb){
  log("— 上傳測速開始…（"+mb+" MB）");
  const bytes = mb*1024*1024;
  // 產生指定大小的資料（全 0 即可）
  const buf = new Uint8Array(bytes);
  const t0 = performance.now();
  const res = await fetch("?api=upload&x="+Math.random(), {
    method: "POST",
    body: buf,
    headers: {"Content-Type":"application/octet-stream"},
    cache: "no-store"
  });
  if (!res.ok) throw new Error("上傳 HTTP "+res.status);
  const j = await res.json();
  const dt = (performance.now() - t0) / 1000;
  const mbps = (j.received*8/1e6)/dt;
  log(`— 上傳完成：${(j.received/1e6).toFixed(2)} MB，耗時 ${dt.toFixed(2)} s → ${mbpsFmt(mbps)} Mbps`);
  return { bytes: j.received, seconds: dt, mbps };
}

function updateUp(u){
  $("kpiUp").textContent = isFinite(u.mbps) ? mbpsFmt(u.mbps) : "—";
}

// === Gauge modal helpers ===
(function(){
  const gback = document.getElementById("gback");
  const gbar = document.getElementById("gbar");
  const gval = document.getElementById("gval");
  const gstage = document.getElementById("gstage");
  const gclose = document.getElementById("gclose");
  const gbtnClose = document.getElementById("gbtnClose");
  const btnGauge = document.getElementById("btnGauge");
  const CIRC = 2*Math.PI*86;
  const ARC = CIRC * 0.75; // 270°
  let gmax = 100;

  function gaugeOpen(stageText){
    gback.classList.add("show");
    gstage.textContent = stageText || "準備中…";
    gval.textContent = "0.0";
    gbar.setAttribute("stroke-dasharray", "0 "+ARC.toFixed(1));
  }
  function gaugeClose(){ gback.classList.remove("show"); }
  function gaugeSet(mbps, stageText){
    if (typeof stageText === "string") gstage.textContent = stageText;
    if (!isFinite(mbps)) return;
    if (mbps > gmax*0.9) gmax = mbps>500?1000: (mbps>200?500:200);
    const frac = Math.max(0, Math.min(1, mbps / gmax));
    const filled = ARC * frac;
    gbar.setAttribute("stroke-dasharray", filled.toFixed(1) + " " + (ARC-filled).toFixed(1));
    gval.textContent = (mbps).toFixed(1);
  }
  [gclose, gbtnClose].forEach(el => el && el.addEventListener("click", gaugeClose));
  if (btnGauge){
    btnGauge.addEventListener("click", () => {
      gmax = 100;
      gaugeOpen("正在準備測試…");
      document.getElementById("btnStart")?.click();
    });
  }
  // Wrap updateDown/Up
  if (typeof updateDown === "function"){
    const __updateDown = updateDown;
    window.updateDown = function(d){
      __updateDown(d);
      try { gaugeSet(d.mbps, "下載速度"); } catch(e){}
    }
  }
  if (typeof updateUp === "function"){
    const __updateUp = updateUp;
    window.updateUp = function(d){
      __updateUp(d);
      try { gaugeSet(d.mbps, "上傳速度"); } catch(e){}
    }
  }
  // Stage hints via log
  const __log = window.log;
  window.log = function(s){
    try {
      const t = (typeof s==="string")? s : JSON.stringify(s);
      if (/下載測速開始/.test(t)) gaugeOpen("正在測試下載速度…");
      if (/上傳測速開始/.test(t)) gaugeOpen("正在測試上傳速度…");
      if (/全部完成/.test(t)) gaugeClose();
    } catch(e){}
    return __log(s);
  }
})();
</script>
</body>
</html>
