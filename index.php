<?php
require_once __DIR__ . '/lib.php';
$config = stats_config();
$days = isset($_GET['days']) ? (int)$_GET['days'] : (int)$config['dashboard_days'];
if ($days < 1 || $days > 365) $days = (int)$config['dashboard_days'];
$metrics = stats_metrics($days);
$pdo = stats_db();
$recent_devices = $pdo->query('SELECT device_id, first_seen, last_seen, first_version, last_version FROM devices ORDER BY last_seen DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
foreach ($recent_devices as $k => $row) {
    $recent_devices[$k]['first_seen_text'] = date('Y-m-d H:i:s', (int)$row['first_seen']);
    $recent_devices[$k]['last_seen_text'] = date('Y-m-d H:i:s', (int)$row['last_seen']);
}
$recent_events = $pdo->query('SELECT device_id, name, label, value, page, version, ts FROM events ORDER BY ts DESC LIMIT 50')->fetchAll(PDO::FETCH_ASSOC);
foreach ($recent_events as $k => $row) {
    $recent_events[$k]['ts_text'] = date('Y-m-d H:i:s', (int)$row['ts']);
}
$json_flags = 0;
if (defined('JSON_UNESCAPED_UNICODE')) $json_flags |= JSON_UNESCAPED_UNICODE;
?>
<!doctype html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>AIDE PLUS 设备统计（公开查看）</title>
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
  <h1>AIDE PLUS 设备统计 <span style="font-size:12px;color:#94a3b8">公开查看</span></h1>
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

  <div class="panel">
    <b>最近设备记录（50 条）</b>
    <div style="overflow:auto;max-height:360px;margin-top:8px">
      <table>
        <thead><tr><th>设备ID</th><th>首次出现</th><th>最后出现</th><th>首次版本</th><th>当前版本</th></tr></thead>
        <tbody id="deviceRows"></tbody>
      </table>
    </div>
  </div>

  <div class="panel">
    <b>最近事件记录（50 条）</b>
    <div style="overflow:auto;max-height:360px;margin-top:8px">
      <table>
        <thead><tr><th>时间</th><th>设备ID</th><th>事件</th><th>label</th><th>value</th><th>page</th><th>版本</th></tr></thead>
        <tbody id="eventRows"></tbody>
      </table>
    </div>
  </div>
</div>
<script>
var DATA = <?php echo json_encode($metrics, $json_flags); ?>;
var RECENT_DEVICES = <?php echo json_encode($recent_devices, $json_flags); ?>;
var RECENT_EVENTS = <?php echo json_encode($recent_events, $json_flags); ?>;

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

function render(d) {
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

  $('deviceRows').innerHTML = (RECENT_DEVICES || []).map(function(x){
    return '<tr><td>' + x.device_id + '</td><td>' + x.first_seen_text + '</td><td>' + x.last_seen_text + '</td><td>' + (x.first_version || '') + '</td><td>' + (x.last_version || '') + '</td></tr>';
  }).join('');

  $('eventRows').innerHTML = (RECENT_EVENTS || []).map(function(x){
    return '<tr><td>' + x.ts_text + '</td><td>' + x.device_id + '</td><td>' + (x.name || '') + '</td><td>' + (x.label || '') + '</td><td>' + x.value + '</td><td>' + (x.page || '') + '</td><td>' + (x.version || '') + '</td></tr>';
  }).join('');
}
render(DATA);
</script>
</body>
</html>
