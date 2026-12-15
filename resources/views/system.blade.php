@extends('layouts.app')
@section('title', 'IT / System · Hume Cement TPM Competency')

@section('content')
@php
  $guides = ['windows', 'mysql', 'docker', 'linux'];
  $tab = fn (string ...$names) => in_array($activeTab, $names, true) ? 'active' : '';
@endphp
<section class="hero">
  <span class="eyebrow">{{ icon('settings', 14) }} IT / System &middot; for IT administrators</span>
  <h1>EFLOW System Administration</h1>
  <p>Sign-in settings, backups and server setup. People and training are under <a href="{{ url('/admin') }}">Plant Setup</a>.</p>
</section>

@if ($message)
<div class="alert success">
  <span><strong>Notice:</strong> {{ $message }}</span>
  <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
</div>
@endif
@if ($error)
<div class="alert error">
  <span><strong>Error:</strong> {{ $error }}</span>
  <span style="cursor:pointer;" onclick="this.parentElement.remove();">&times;</span>
</div>
@endif
@if ($server['debug'] && $server['environment'] === 'production')
<div class="alert error"><span><strong>Warning:</strong> debug mode is on. Set <code>APP_DEBUG=false</code> in <code>.env</code> so error details are not shown to users.</span></div>
@endif

{{-- System status at a glance --}}
<div class="card sysrow">
  <div>
    <small>Sign-in (Active Directory)</small>
    @if ($ldap['enabled'])
    <b id="ldap-state"><i class="dot"></i>Checking&hellip;</b>
    @else
    <b><i class="dot bad"></i>Switched off</b>
    @endif
    <span id="ldap-detail">{{ $ldap['host'] }}:{{ $ldap['port'] }}</span>
  </div>
  <div>
    <small>Database</small>
    <b><i class="dot ok"></i>{{ $db->engine_display }}</b>
    <span title="{{ $db->path }}">{{ $db->filename }} &middot; {{ $db->size_formatted }}</span>
  </div>
  <div>
    <small>Data</small>
    <b>{{ $db->employees_count }} people</b>
    <span>{{ $db->assessments_count }} assessments &middot; {{ $db->competencies_count }} skills</span>
  </div>
  <div>
    <small>Server</small>
    <b>{{ $server['address'] }}</b>
    <span>PHP {{ $server['php'] }} &middot; Laravel {{ $server['laravel'] }} &middot; {{ $server['environment'] }}</span>
  </div>
</div>

<div class="card">
  <div class="tabs">
    <button class="tab-btn {{ $tab('ldap') }}" data-tab="tab-ldap" onclick="switchAdminTab(this)">{{ icon('lock', 15) }} Sign-in (Active Directory)</button>
    <button class="tab-btn {{ $tab('actions') }}" data-tab="tab-actions" onclick="switchAdminTab(this)">{{ icon('database', 15) }} Backup &amp; maintenance</button>
    <button class="tab-btn {{ $tab(...$guides) }}" data-tab="tab-guides" onclick="switchAdminTab(this)">{{ icon('terminal', 15) }} Server setup guides</button>
  </div>

  {{-- SIGN-IN --}}
  <div id="tab-ldap" class="tab-pane {{ $tab('ldap') }}">
    <div class="grid two">
      <div class="panel form-stack">
        <h3>Connection settings</h3>
        <table>
          <tbody>
            <tr><td>Active Directory sign-in</td><td><strong>{{ $ldap['enabled'] ? 'On' : 'Off' }}</strong></td></tr>
            <tr><td>Server name or IP</td><td><code>{{ $ldap['host'] }}</code></td></tr>
            <tr><td>Port</td><td><code>{{ $ldap['port'] }}</code></td></tr>
            <tr><td>Domain name</td><td><code>{{ $ldap['domain'] }}</code></td></tr>
            <tr><td>Search base {{ tip('Where user accounts are looked up, for example DC=hume,DC=net.') }}</td><td><code>{{ $ldap['base_dn'] }}</code></td></tr>
            <tr><td>Encrypted connection (LDAPS)</td><td><strong>{{ $ldap['use_ssl'] ? 'Yes' : 'No' }}</strong></td></tr>
            <tr><td>Look-up account {{ tip('Optional. Lets Plant Setup list people from Active Directory when adding a person.') }}</td><td><strong>{{ $lookupAccount ? 'Set' : 'Not set' }}</strong></td></tr>
            <tr><td>Always administrators</td><td>{{ $adminUsers ? implode(', ', $adminUsers) : 'Nobody listed' }}</td></tr>
            <tr><td>Emergency local admin {{ tip('Used when Active Directory is down. It is switched off while no password is set.') }}</td>
                <td><code>{{ $localAdmin }}</code> &middot; <strong>{{ $localAdminOn ? 'password set' : 'switched off' }}</strong></td></tr>
          </tbody>
        </table>
        <p class="hint" style="margin:0;">These are read from the <code>.env</code> file on the server and cannot be changed from this page. After editing that file, run <code>php artisan config:clear</code>.</p>
      </div>

      <div class="panel form-stack">
        <h3>Test a login</h3>
        <p class="hint" style="margin:0;">Try any Hume account to confirm sign-in works. Accepted: <code>username</code>, <code>username@{{ $ldap['domain'] }}</code> or <code>{{ strtoupper(explode('.', $ldap['domain'])[0]) }}\username</code>. You stay signed in as yourself.</p>
        <label>Username
          <input type="text" id="test-username" autocomplete="off" placeholder="e.g. mohd.ali">
        </label>
        <label>Password
          <input type="password" id="test-password" autocomplete="off">
        </label>
        <div class="btn-row">
          <button type="button" class="btn sec" onclick="runCredentialTest()">Test this login</button>
          <button type="button" class="btn sec" onclick="checkDirectory(true)" id="test-btn">&#x21bb; Check server connection</button>
        </div>
        <div id="test-result" style="display:none; padding:12px; border-radius:8px; font-size:13px;"></div>
      </div>
    </div>
  </div>

  {{-- BACKUP & MAINTENANCE --}}
  <div id="tab-actions" class="tab-pane {{ $tab('actions') }}">
    <div class="action-list">
      <div class="action">
        <div><b>Download a database backup</b>
          <span>@if ($db->engine === 'sqlite')Saves a copy of all people, assessments and training to your computer.@else The data is on a {{ $db->engine_display }} server ({{ $db->path }}). Back it up there, for example with mysqldump or HeidiSQL.@endif</span></div>
        @if ($db->engine === 'sqlite')<a href="{{ url('/admin/system/backup') }}" class="btn">{{ icon('download', 15) }} Download backup</a>@endif
      </div>
      <div class="action">
        <div><b>Update database structure</b><span>Safe to run any time. Adds missing tables and columns after an upgrade.</span></div>
        <form method="post" action="{{ url('/admin/system/migrate') }}">@csrf<button type="submit" class="btn sec">Run update</button></form>
      </div>
      <div class="action">
        <div><b>Reports</b><span>PDF and Excel reports are made fresh each time one is downloaded, so there is nothing to rebuild.</span></div>
        <a href="{{ url('/reports') }}" class="btn sec">{{ icon('report', 15) }} Open reports</a>
      </div>
    </div>
    <p class="hint">Server time: {{ $server['time'] }}</p>
  </div>

  {{-- SERVER SETUP GUIDES --}}
  <div id="tab-guides" class="tab-pane {{ $tab(...$guides) }}">
    <p class="hint" style="margin:0 0 12px;">Only needed when installing or moving the system.</p>
    <div class="panel">
      <h3 style="margin:0 0 6px;">Installation and live switch guide</h3>
      <p style="margin:0 0 8px;">The full steps are in <code>docs/DEPLOY.md</code> in the project folder: running with Docker, running on a plain web server, moving the data over from the Python version, switching the live address and going back if needed.</p>
      <p style="margin:0;">Files used: <code>Dockerfile</code>, <code>docker-compose.yml</code>, <code>.env.production.example</code>, <code>deploy/nginx.conf</code>. Health check address: <code>{{ url('/healthz') }}</code></p>
    </div>
  </div>
</div>
@endsection

@push('scripts')
<script>
const STATUS_URL = {{ Js::from(url('/admin/system/ldap-status')) }};
const TEST_URL = {{ Js::from(url('/admin/system/test-login')) }};
const DIRECTORY_ON = {{ Js::from((bool) $ldap['enabled']) }};

function switchAdminTab(button) {
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.querySelectorAll('.tab-pane').forEach(p => p.classList.remove('active'));
  button.classList.add('active');
  document.getElementById(button.dataset.tab).classList.add('active');
}

function showResult(ok, lines) {
  const box = document.getElementById('test-result');
  const tone = ok === null ? ['var(--surface-3)', 'var(--ink)', 'var(--line)'] : ok ? ['var(--ok-soft)', 'var(--ok)', 'var(--ok-line)'] : ['var(--bad-soft)', 'var(--bad)', 'var(--bad-line)'];
  box.style.display = 'block';
  box.style.background = tone[0];
  box.style.color = tone[1];
  box.style.border = '1px solid ' + tone[2];
  box.replaceChildren();
  lines.forEach((line, i) => {
    const row = document.createElement(i === 0 ? 'strong' : 'div');
    row.textContent = line;
    box.appendChild(row);
  });
}

function checkDirectory(report) {
  const state = document.getElementById('ldap-state');
  const button = document.getElementById('test-btn');
  if (report) { button.disabled = true; showResult(null, ['Checking the connection...']); }
  fetch(STATUS_URL, { headers: { 'Accept': 'application/json' } })
    .then(r => r.json())
    .then(data => {
      const ok = data.status === 'connected';
      if (state) {
        state.replaceChildren(Object.assign(document.createElement('i'), { className: 'dot ' + (ok ? 'ok' : 'bad') }), ok ? 'Connected' : 'Not reachable');
        document.getElementById('ldap-detail').textContent = data.host + ':' + data.port + (data.latency_ms ? ' · ' + data.latency_ms + ' ms' : '');
      }
      if (report) {
        showResult(ok, ok
          ? ['Active Directory is reachable.', 'Server: ' + data.host + ':' + data.port, 'Response time: ' + data.latency_ms + ' ms']
          : ['Active Directory cannot be reached.', data.error || 'The domain controller did not answer.']);
      }
    })
    .catch(err => { if (report) showResult(false, ['The check could not be run.', String(err)]); })
    .finally(() => { button.disabled = false; });
}

function runCredentialTest() {
  const user = document.getElementById('test-username').value.trim();
  const pass = document.getElementById('test-password').value;
  if (!user || !pass) { showResult(false, ['Please enter both a username and a password.']); return; }
  showResult(null, ['Checking this login...']);
  fetch(TEST_URL, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
    body: JSON.stringify({ username: user, password: pass })
  })
    .then(r => r.json())
    .then(data => {
      document.getElementById('test-password').value = '';
      if (data.status === 'ok') {
        showResult(true, ['Sign-in works for this account.', 'Name: ' + (data.user.display_name || '-'), 'Username: ' + data.user.username,
          'E-mail: ' + (data.user.email || '-'), 'Department: ' + (data.user.department || '-'), 'Access: ' + data.user.role,
          'Checked against: ' + (data.user.source === 'local' ? 'the local admin account' : 'Active Directory')]);
      } else {
        showResult(false, ['Sign-in failed.', data.error || data.message || 'The username or password is not correct.']);
      }
    })
    .catch(err => showResult(false, ['The test could not be run.', String(err)]));
}

if (DIRECTORY_ON) checkDirectory(false);
</script>
@endpush
