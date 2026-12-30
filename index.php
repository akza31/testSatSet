<?php
session_start();

// Parser .env sederhana (tanpa Composer)
function loadEnv($path)
{
  $env = [];
  if (!file_exists($path)) return $env;
  foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
    [$k, $v] = explode('=', $line, 2);
    $env[trim($k)] = trim($v, " \t\n\r\0\x0B\"'");
  }
  return $env;
}

$env          = loadEnv(__DIR__ . '/.env');
$authUrl      = rtrim($env['SATUSEHAT_AUTH_URL'] ?? '', '/');
$baseUrl      = rtrim($env['SATUSEHAT_BASE_URL'] ?? '', '/');
$clientId     = $env['SATUSEHAT_CLIENT_ID'] ?? '';
$clientSecret = $env['SATUSEHAT_CLIENT_SECRET'] ?? '';
$orgId        = $env['SATUSEHAT_ORG_ID'] ?? '';

if (!isset($_SESSION['vars'])) {
  $_SESSION['vars'] = [];
}

$collectionsDir = __DIR__ . '/collections';
if (!is_dir($collectionsDir)) {
  @mkdir($collectionsDir, 0755, true);
}

// Endpoint AJAX internal
if (isset($_GET['action'])) {
  header('Content-Type: application/json');

  // 1. Info Environment (tanpa membocorkan client_secret)
  if ($_GET['action'] === 'env') {
    echo json_encode([
      'base_url'          => $baseUrl,
      'org_id'            => $orgId,
      'has_client_id'     => $clientId !== '',
      'has_client_secret' => $clientSecret !== '',
      'token_active'      => !empty($_SESSION['token']) && ($_SESSION['token_exp'] ?? 0) > time(),
      'token_exp'         => isset($_SESSION['token_exp']) ? date('H:i:s', $_SESSION['token_exp']) : null,
      'vars'              => $_SESSION['vars']
    ]);
    exit;
  }

  // 2. Get OAuth2 Token
  if ($_GET['action'] === 'token' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $ch = curl_init($authUrl . '/accesstoken?grant_type=client_credentials');
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_POST           => true,
      CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
      CURLOPT_POSTFIELDS     => http_build_query([
        'client_id'     => $clientId,
        'client_secret' => $clientSecret
      ]),
      CURLOPT_TIMEOUT        => 30
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err) {
      echo json_encode(['error' => $err]);
      exit;
    }
    $data = json_decode($resp, true);
    if ($code >= 200 && $code < 300 && !empty($data['access_token'])) {
      $_SESSION['token']     = $data['access_token'];
      $_SESSION['token_exp'] = time() + (int)($data['expires_in'] ?? 3600) - 60;
      echo json_encode([
        'status'        => $code,
        'message'       => 'Token aktif',
        'expires_in'    => $data['expires_in'] ?? 3600,
        'token_preview' => substr($data['access_token'], 0, 20) . '...'
      ]);
    } else {
      echo json_encode(['status' => $code, 'response' => $data ?: $resp]);
    }
    exit;
  }

  // 3. List semua file collection (.json / .js) di folder collections/
  if ($_GET['action'] === 'modules') {
    $files = glob($collectionsDir . '/*.{json,js}', GLOB_BRACE) ?: [];
    sort($files);
    $list = array_map(fn($f) => basename($f), $files);
    echo json_encode($list);
    exit;
  }

  // 4. Load isi satu modul collection
  if ($_GET['action'] === 'load') {
    $name = basename($_GET['file'] ?? '');
    $path = $collectionsDir . '/' . $name;
    if (!$name || !is_file($path)) {
      http_response_code(404);
      echo json_encode(['error' => 'File tidak ditemukan']);
      exit;
    }
    $content = file_get_contents($path);
    // Jika file berbentuk .js (misal: const data = {...}; atau export default {...};), ambil JSON-nya saja
    if (str_ends_with(strtolower($name), '.js')) {
      $content = preg_replace('/^[^{]*|[^}]*$/', '', $content);
    }
    echo $content;
    exit;
  }

  // 5. Jalankan Request Proxy ke SATUSEHAT
  if ($_GET['action'] === 'run' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $input     = json_decode(file_get_contents('php://input'), true) ?: [];
    $method    = strtoupper($input['method'] ?? 'GET');
    $url       = $input['url'] ?? '';
    $body      = $input['body'] ?? '';
    $headers   = $input['headers'] ?? [];
    $extraVars = $input['vars'] ?? [];

    if (is_array($extraVars)) {
      $_SESSION['vars'] = array_merge($_SESSION['vars'], $extraVars);
    }

    $vars = array_merge([
      'auth_url'        => $authUrl,
      'base_url'        => $baseUrl,
      'Org_id'          => $orgId,
      'org_id'          => $orgId,
      'organization_id' => $orgId,
      'token'           => $_SESSION['token'] ?? ''
    ], $_SESSION['vars']);

    $replace = function ($str) use ($vars) {
      return preg_replace_callback('/\{\{\s*([\w.-]+)\s*\}\}/', function ($m) use ($vars) {
        return isset($vars[$m[1]]) && $vars[$m[1]] !== '' ? $vars[$m[1]] : $m[0];
      }, $str);
    };

    $finalUrl = $replace($url);
    // Replace path variable Postman seperti /:id
    if (str_contains($finalUrl, ':id') && !empty($vars['Encounter_id'])) {
      $finalUrl = str_replace(':id', $vars['Encounter_id'], $finalUrl);
    }

    $curlHeaders = [];
    $hasAuth = false;
    $hasCT   = false;
    foreach ($headers as $k => $v) {
      if ($v === '' || $v === null) continue;
      $lk = strtolower($k);
      if ($lk === 'authorization') $hasAuth = true;
      if ($lk === 'content-type')  $hasCT   = true;
      $curlHeaders[] = "$k: " . $replace((string)$v);
    }
    if (!$hasAuth && !empty($_SESSION['token'])) {
      $curlHeaders[] = 'Authorization: Bearer ' . $_SESSION['token'];
    }
    if (!$hasCT && !in_array($method, ['GET', 'HEAD'])) {
      $curlHeaders[] = 'Content-Type: application/json';
    }

    $start = microtime(true);
    $ch = curl_init($finalUrl);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_CUSTOMREQUEST  => $method,
      CURLOPT_HTTPHEADER     => $curlHeaders,
      CURLOPT_TIMEOUT        => 30
    ]);
    if (!in_array($method, ['GET', 'HEAD']) && $body !== '') {
      curl_setopt($ch, CURLOPT_POSTFIELDS, $replace($body));
    }
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    $ms   = round((microtime(true) - $start) * 1000);
    curl_close($ch);

    if ($err) {
      echo json_encode(['error' => $err, 'final_url' => $finalUrl]);
      exit;
    }
    $json = json_decode($resp, true);
    echo json_encode([
      'status'    => $code,
      'time_ms'   => $ms,
      'final_url' => $finalUrl,
      'data'      => $json !== null ? $json : $resp
    ]);
    exit;
  }

  // 6. Simpan satu variabel manual / auto-capture
  if ($_GET['action'] === 'setvar' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    if (!empty($in['key'])) {
      $_SESSION['vars'][$in['key']] = $in['value'] ?? '';
    }
    echo json_encode(['ok' => true, 'vars' => $_SESSION['vars']]);
    exit;
  }

  echo json_encode(['error' => 'Action tidak dikenal']);
  exit;
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
  <meta charset="utf-8">
  <title>SATUSEHAT Multi-Module Tester</title>
  <style>
    * {
      box-sizing: border-box
    }

    body {
      font-family: Segoe UI, Arial, sans-serif;
      margin: 0;
      background: #f5f6f8;
      color: #222
    }

    header {
      background: #0f766e;
      color: #fff;
      padding: 12px 20px;
      display: flex;
      justify-content: space-between;
      align-items: center
    }

    .env-bar {
      display: flex;
      gap: 14px;
      align-items: center;
      font-size: 13px;
      background: #115e59;
      padding: 8px 20px;
      color: #e6fffa;
      flex-wrap: wrap
    }

    .bar {
      display: flex;
      gap: 10px;
      padding: 10px 20px;
      background: #fff;
      border-bottom: 1px solid #ddd;
      flex-wrap: wrap;
      align-items: center
    }

    input,
    select,
    textarea,
    button {
      padding: 7px 9px;
      border: 1px solid #ccc;
      border-radius: 4px;
      font-family: inherit
    }

    button {
      background: #0f766e;
      color: #fff;
      border: none;
      cursor: pointer;
      font-weight: 600
    }

    button:hover {
      background: #0d9488
    }

    button.sec {
      background: #fff;
      color: #0f766e
    }

    #q {
      flex: 1;
      min-width: 180px
    }

    .layout {
      display: grid;
      grid-template-columns: 1fr 1.15fr;
      gap: 14px;
      padding: 14px 20px
    }

    @media(max-width:920px) {
      .layout {
        grid-template-columns: 1fr
      }
    }

    details {
      background: #fff;
      border: 1px solid #ddd;
      border-radius: 6px;
      margin: 6px 0;
      padding: 6px 10px
    }

    summary {
      cursor: pointer;
      font-weight: 600;
      font-size: 14px
    }

    .req {
      display: flex;
      gap: 10px;
      padding: 6px 4px;
      border-top: 1px solid #eee;
      font-size: 13px;
      cursor: pointer
    }

    .req:hover {
      background: #f0fdfa
    }

    .req.active {
      background: #ccfbf1
    }

    .m {
      min-width: 52px;
      text-align: center;
      border-radius: 3px;
      color: #fff;
      font-size: 11px;
      padding: 2px 4px;
      height: fit-content;
      font-weight: 600
    }

    .GET {
      background: #2e9e5b
    }

    .POST {
      background: #e8a317
    }

    .PUT {
      background: #2f7de1
    }

    .PATCH {
      background: #8e5bd9
    }

    .DELETE {
      background: #d9443f
    }

    .url {
      color: #666;
      font-size: 11px;
      word-break: break-all
    }

    .panel {
      background: #fff;
      border: 1px solid #ddd;
      border-radius: 6px;
      padding: 14px;
      height: fit-content;
      position: sticky;
      top: 12px
    }

    .row {
      display: flex;
      gap: 8px;
      margin-bottom: 8px
    }

    textarea {
      width: 100%;
      font-family: Consolas, monospace;
      font-size: 12px
    }

    pre {
      background: #111827;
      color: #e5e7eb;
      padding: 12px;
      border-radius: 6px;
      overflow: auto;
      max-height: 360px;
      font-size: 12px;
      margin: 4px 0 0
    }

    label {
      font-size: 12px;
      font-weight: 600;
      color: #444;
      display: block;
      margin: 8px 0 4px
    }

    .vars-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
      gap: 6px;
      margin-top: 6px
    }

    .vars-grid input {
      width: 100%;
      font-size: 11px;
      padding: 4px 6px
    }

    .vars-grid span {
      font-size: 11px;
      color: #555;
      display: block
    }

    #stat {
      margin-left: auto;
      color: #555;
      font-size: 13px
    }
  </style>
  <link rel="icon" href="logoku.png" type="image/png">
</head>

<body>
  <header>
      <h2 style="margin:0;font-size:17px">  <img src="logoku.png" alt="Logo" style="height:32px;margin-right:8px;border-radius:50%">SATUSEHAT Multi-Module Tester (PHP + .env)</h2>
    <button class="sec" id="btnToken">Get Access Token</button>
  </header>
  <div class="env-bar" id="envBar">Memuat .env...</div>
  <div class="bar">
    <select id="modSelect">
      <option value="">-- Pilih Modul --</option>
    </select>
    <input type="file" id="f" accept=".json,.js" title="Upload manual di luar folder collections/">
    <input id="q" placeholder="Cari nama atau URL...">
    <select id="m">
      <option value="">Semua method</option>
      <option>GET</option>
      <option>POST</option>
      <option>PUT</option>
      <option>PATCH</option>
      <option>DELETE</option>
    </select>
    <span id="stat"></span>
  </div>

  <div class="layout">
    <div>
      <details>
        <summary>Variabel Collection (Auto-fill / Manual)</summary>
        <div class="vars-grid" id="varsBox"></div>
      </details>
      <main id="out">Pilih modul dari dropdown atau upload file collection (.json / .js) untuk memulai.</main>
    </div>

    <section class="panel">
      <div style="font-weight:600;margin-bottom:8px" id="reqTitle">Pilih salah satu request</div>
      <div class="row">
        <select id="reqMethod">
          <option>GET</option>
          <option>POST</option>
          <option>PUT</option>
          <option>PATCH</option>
          <option>DELETE</option>
        </select>
        <input id="reqUrl" style="flex:1" placeholder="{{base_url}}/...">
        <button id="btnSend">Kirim</button>
      </div>
      <label>Headers (JSON)</label>
      <textarea id="reqHeaders" rows="2">{}</textarea>
      <label>Body (JSON / Raw)</label>
      <textarea id="reqBody" rows="9" placeholder="Kosongkan untuk GET"></textarea>
      <label>Response <span id="resMeta" style="font-weight:400;color:#666"></span></label>
      <pre id="resOut">Belum ada response.</pre>
    </section>
  </div>

  <script>
    const $ = id => document.getElementById(id);
    let tree = null,
      flatReqs = [],
      activeReq = null;
    const defaultVars = [
      'Patient_id', 'Patient_Name', 'Practitioner_id', 'Practitioner_Name',
      'Divisi_id', 'Pelayanan_id', 'Location_IGD', 'Location_RT', 'Location_RTK',
      'Location_RR', 'Location_RO', 'Encounter_id', 'ServiceRequest_Pengantar'
    ];
    let colVars = {};

    function esc(s) {
      return String(s).replace(/[&<>"]/g, c => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;'
      } [c]))
    }

    function renderVars() {
      const keys = [...new Set([...defaultVars, ...Object.keys(colVars)])];
      $('varsBox').innerHTML = keys.map(k =>
        `<div><span>{{${esc(k)}}}</span><input data-var="${esc(k)}" value="${esc(colVars[k]||'')}" onchange="saveVar('${esc(k)}', this.value)"></div>`
      ).join('');
    }

    window.saveVar = async (key, value) => {
      colVars[key] = value;
      await fetch('?action=setvar', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({
          key,
          value
        })
      });
    };

    async function loadEnv() {
      try {
        const r = await fetch('?action=env');
        const d = await r.json();
        colVars = d.vars || {};
        $('envBar').innerHTML =
          `<span><b>Base URL:</b> ${esc(d.base_url||'-')}</span>` +
          `<span><b>Org ID:</b> ${esc(d.org_id||'-')}</span>` +
          `<span><b>Client ID:</b> ${d.has_client_id?'OK':'Belum'}</span>` +
          `<span><b>Token:</b> ${d.token_active?'Aktif (s/d '+d.token_exp+')':'Belum ada'}</span>`;
        renderVars();
      } catch (e) {
        $('envBar').textContent = 'Gagal membaca .env';
      }
    }

    async function loadModules() {
      try {
        const r = await fetch('?action=modules');
        const files = await r.json();
        const sel = $('modSelect');
        sel.innerHTML = '<option value="">-- Pilih Modul (' + files.length + ') --</option>' +
          files.map(f => `<option value="${esc(f)}">${esc(f)}</option>`).join('');
      } catch (e) {
        console.error('Gagal memuat daftar modul:', e);
      }
    }

    $('modSelect').onchange = async () => {
      const file = $('modSelect').value;
      if (!file) return;
      $('out').textContent = 'Memuat ' + file + '...';
      try {
        const r = await fetch('?action=load&file=' + encodeURIComponent(file));
        const json = await r.json();
        if (json.error) throw new Error(json.error);
        flatReqs = [];
        activeReq = null;
        tree = parse(json.item || []);
        draw();
      } catch (e) {
        $('out').textContent = 'Gagal memuat modul: ' + e.message;
      }
    };

    $('btnToken').onclick = async () => {
      $('resOut').textContent = 'Mengambil token...';
      const r = await fetch('?action=token', {
        method: 'POST'
      });
      const d = await r.json();
      $('resMeta').textContent = d.status ? `• ${d.status}` : '';
      $('resOut').textContent = JSON.stringify(d, null, 2);
      loadEnv();
    };

    function parse(items) {
      return items.map(i => {
        if (i.item) return {
          folder: true,
          name: i.name,
          children: parse(i.item)
        };
        const req = i.request || {};
        const headers = {};
        (req.header || []).forEach(h => {
          if (!h.disabled) headers[h.key] = h.value;
        });
        const rawUrl = typeof req.url === 'string' ? req.url : (req.url?.raw || '');
        const idx = flatReqs.length;
        const obj = {
          idx,
          name: i.name,
          method: req.method || 'GET',
          url: rawUrl,
          headers,
          body: req.body?.raw || '',
          event: i.event || []
        };
        flatReqs.push(obj);
        return obj;
      });
    }

    function render(nodes, q, m) {
      let html = '',
        count = 0;
      for (const n of nodes) {
        if (n.folder) {
          const r = render(n.children, q, m);
          if (r.count) {
            html += `<details ${q||m?'open':''}><summary>${esc(n.name)} (${r.count})</summary>${r.html}</details>`;
            count += r.count;
          }
        } else {
          const hit = (!m || n.method === m) && (!q || (n.name + n.url).toLowerCase().includes(q));
          if (hit) {
            count++;
            const act = activeReq && activeReq.idx === n.idx ? 'active' : '';
            html += `<div class="req ${act}" onclick="selectReq(${n.idx})">
          <span class="m ${n.method}">${n.method}</span>
          <div>${esc(n.name)}<div class="url">${esc(n.url)}</div></div>
        </div>`;
          }
        }
      }
      return {
        html,
        count
      };
    }

    window.selectReq = idx => {
      activeReq = flatReqs[idx];
      $('reqTitle').textContent = activeReq.name;
      $('reqMethod').value = activeReq.method;
      $('reqUrl').value = activeReq.url;
      $('reqHeaders').value = JSON.stringify(activeReq.headers, null, 2);
      $('reqBody').value = activeReq.body;
      draw();
    };

    function draw() {
      if (!tree) return;
      const r = render(tree, $('q').value.toLowerCase(), $('m').value);
      $('out').innerHTML = r.html || 'Tidak ada hasil.';
      $('stat').textContent = r.count + ' request';
    }

    // Auto-capture variable dari test script Postman (pm.collectionVariables.set("Key", data.id))
    function autoCapture(data) {
      if (!activeReq || !data || typeof data !== 'object') return;
      if (!data.id) return;
      const script = (activeReq.event.find(e => e.listen === 'test')?.script?.exec || []).join('\n');
      const m = script.match(/set\(\s*["']([^"']+)["']\s*,\s*data\.id\s*\)/);
      if (m && m[1]) {
        saveVar(m[1], data.id);
        renderVars();
      }
    }

    $('btnSend').onclick = async () => {
      let headers = {};
      try {
        headers = JSON.parse($('reqHeaders').value || '{}');
      } catch (e) {
        return alert('JSON Headers tidak valid');
      }

      $('resOut').textContent = 'Mengirim...';
      $('resMeta').textContent = '';

      const r = await fetch('?action=run', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({
          method: $('reqMethod').value,
          url: $('reqUrl').value,
          headers,
          body: $('reqBody').value,
          vars: colVars
        })
      });
      const d = await r.json();
      if (d.status) {
        $('resMeta').textContent = `• HTTP ${d.status} • ${d.time_ms} ms • ${d.final_url}`;
        $('resOut').textContent = typeof d.data === 'string' ? d.data : JSON.stringify(d.data, null, 2);
        if (d.status >= 200 && d.status < 300) autoCapture(d.data);
      } else {
        $('resOut').textContent = JSON.stringify(d, null, 2);
      }
    };

    $('f').onchange = e => {
      const file = e.target.files[0];
      if (!file) return;
      const rd = new FileReader();
      rd.onload = () => {
        try {
          let text = rd.result;
          if (file.name.toLowerCase().endsWith('.js')) {
            text = text.replace(/^[^{]*|[^}]*$/g, '');
          }
          flatReqs = [];
          activeReq = null;
          tree = parse(JSON.parse(text).item || []);
          $('modSelect').value = '';
          draw();
        } catch (x) {
          $('out').textContent = 'File tidak valid: ' + x.message;
        }
      };
      rd.readAsText(file);
    };

    $('q').oninput = draw;
    $('m').onchange = draw;
    loadEnv();
    loadModules();
  </script>
</body>

</html>