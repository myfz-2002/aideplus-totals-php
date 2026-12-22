<?php
require_once __DIR__ . '/lib.php';
$config = stats_config();
$token = isset($_GET['token']) ? (string)$_GET['token'] : '';
if (!stats_hash_equals($config['admin_token'], $token)) {
    stats_set_http_code(403);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><h2>403 Forbidden</h2><p>请在 URL 后加 ?token=你的管理令牌</p>';
    exit;
}
$days = isset($_GET['days']) ? (int)$_GET['days'] : (int)$config['dashboard_days'];
if ($days < 1 || $days > 365) $days = (int)$config['dashboard_days'];
$api = 'stats_json.php?token=' . rawurlencode($token) . '&days=' . $days;
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>MikuMikuAR 设备统计</title>
<style>
  body{margin:0;background:#0f172a;color:#e2e8f0;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}
  .wrap{max-width:1200px;margin:0 auto;padding:24px}
  h1{font-size:22px;margin:0 0 16px}
  .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px}
  .card{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:12px 14px}
  .card small{color:#94a3b8}
  .card strong{display:block;font-size:24px;margin-top:6px;color:#f8fafc}
  .panel{background:#1e293b;border:1px solid #334155;border-radius:12px;padding:14px;margin-top:16px}
  canvas{width:100%;height:300px;display:block}
  .legend{display:flex;flex-wrap:wrap;gap:12px;margin:8px 0;color:#cbd5e1;font-size:12px}
  .legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:4px}
  table{width:100%;border-collapse:collapse;font-size:12px}
  th,td{padding:6px 8px;border-bottom:1px solid #334155;text-align:right;white-space:nowrap}
  th:first-child,td:first-child{text-align:left}
  .muted{color:#94a3b8}
  @media(max-width:700px){canvas{height:240px}}
</style>
</head>
<body>
<div class="wrap">
  <h1>AIDE PLUS 设备统计</h1>
  <div class="muted" id="status">加载中...</div>
  <div class="cards" id="cards" style="margin-top:12px"></div>

  <div class="panel">
    <b>日活 / 启动量趋势</b>
    <div class="legend" id="legend1"></div>
    <canvas id="chart1" width="1000" height="300"></canvas>
  </div>

  <div class="panel">
    <b>新版 / 旧版 / 升降级趋势</b>
    <div class="legend" id="legend2"></div>
    <canvas id="chart2" width="1000" height="300"></canvas>
  </div>

  <div class="panel">
    <b>每日明细</b>
    <div style="overflow:auto;max-height:460px;margin-top:8px">
      <table>
        <thead><tr><th>日期</th><th>日活</th><th>启动量</th><th>新设备</th><th>新版</th><th>旧版</th><th>升级</th><th>降级</th></tr></thead>
        <tbody id="rows"></tbody>
      </table>
    </div>
  </div>
</div>
<script>
var API_URL = <?php echo json_encode($api); ?>;

function $(id){ return document.getElementById(id); }

function drawChart(canvasId, labels, series) {
  var c = $(canvasId), ctx = c.getContext('2d');
  var W = c.width, H = c.height, pad = 36;
  ctx.clearRect(0,0,W,H);
  var max = 1;
  series.forEach(function(s){
    s.data.forEach(function(v){ if (v > max) max = v; });
  });
  max = Math.ceil(max / 5) * 5 || 5;

  // grid
  ctx.strokeStyle = '#334155'; ctx.lineWidth = 1; ctx.font = '11px sans-serif'; ctx.fillStyle = '#94a3b8';
  for (var g = 0; g <= 5; g++) {
    var y = pad + (H - pad * 2) * g / 5;
    ctx.beginPath(); ctx.moveTo(pad, y); ctx.lineTo(W - pad, y); ctx.stroke();
    ctx.fillText(String(Math.round(max * (5 - g) / 5)), 4, y + 4);
  }

  var n = labels.length;
  var xAt = function(i){ return pad + (W - pad * 2) * (n === 1 ? 0 : i / (n - 1)); };
  var yAt = function(v){ return H - pad - (H - pad * 2) * (v / max); };

  // x labels
  var step = Math.max(1, Math.ceil(n / 8));
  for (var i = 0; i < n; i += step) {
    ctx.fillStyle = '#94a3b8';
    ctx.fillText(labels[i].substring(5), xAt(i) - 18, H - 10);
  }

  series.forEach(function(s){
    ctx.strokeStyle = s.color; ctx.lineWidth = 2;
    ctx.beginPath();
    for (var i = 0; i < n; i++) {
      var x = xAt(i), y = yAt(s.data[i]);
      if (i === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
    }
    ctx.stroke();
    ctx.fillStyle = s.color;
    for (var i = 0; i < n; i++) {
      ctx.beginPath(); ctx.arc(xAt(i), yAt(s.data[i]), 2, 0, Math.PI * 2); ctx.fill();
    }
  });

  var legend = $(canvasId === 'chart1' ? 'legend1' : 'legend2');
  legend.innerHTML = '';
  series.forEach(function(s){
    var el = document.createElement('span');
    el.innerHTML = '<i style="background:' + s.color + '"></i>' + s.name;
    legend.appendChild(el);
  });
}

function load() {
  fetch(API_URL).then(function(r){ return r.json(); }).then(function(d){
    if (!d.ok) throw new Error(d.error || 'API error');
    $('status').textContent = '最新版：' + (d.latest_version || '-') + ' · 服务器时间：' + d.server_time;

    var cards = [
      ['设备量', d.total_devices],
      ['今日日活', d.dau_today],
      ['同时启动', d.concurrent],
      ['总启动量', d.total_launches],
      ['新版设备', d.new_version_devices],
      ['旧版设备', d.old_version_devices],
      ['自定义事件', d.custom_events_total || 0],
      ['累计升级', d.upgrades_total],
      ['累计降级', d.downgrades_total]
    ];
    $('cards').innerHTML = cards.map(function(x){
      return '<div class="card"><small>' + x[0] + '</small><strong>' + x[1] + '</strong></div>';
    }).join('');

    var trend = d.trend || [];
    var labels = trend.map(function(x){ return x.date; });
    drawChart('chart1', labels, [
      {name:'日活', color:'#38bdf8', data:trend.map(function(x){return x.dau;})},
      {name:'启动量', color:'#a78bfa', data:trend.map(function(x){return x.launches;})},
      {name:'新设备', color:'#34d399', data:trend.map(function(x){return x.new_devices;})}
    ]);
    drawChart('chart2', labels, [
      {name:'新版', color:'#facc15', data:trend.map(function(x){return x.new_version;})},
      {name:'旧版', color:'#fb7185', data:trend.map(function(x){return x.old_version;})},
      {name:'升级', color:'#22c55e', data:trend.map(function(x){return x.upgrades;})},
      {name:'降级', color:'#f97316', data:trend.map(function(x){return x.downgrades;})}
    ]);

    $('rows').innerHTML = trend.slice().reverse().map(function(x){
      return '<tr><td>' + x.date + '</td><td>' + x.dau + '</td><td>' + x.launches + '</td><td>' + x.new_devices + '</td><td>' + x.new_version + '</td><td>' + x.old_version + '</td><td>' + x.upgrades + '</td><td>' + x.downgrades + '</td></tr>';
    }).join('');
  }).catch(function(e){
    $('status').textContent = '加载失败：' + e.message;
  });
}
load();
</script>
</body>
</html>
