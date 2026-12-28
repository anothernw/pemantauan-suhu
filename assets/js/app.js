(() => {
  const state = {
    rooms: [],
    settings: {},
    activeTab: 'realtime',
    chart: null,
  };

  const tabTitles = {
    realtime: 'Dashboard Realtime',
    history: 'Grafik & Riwayat',
    alerts: 'Peringatan (Alert)',
    rooms: 'Ruangan & Perangkat',
    reports: 'Laporan & Ekspor',
    settings: 'Pengaturan Sistem',
    docs: 'Wiring Diagram & Panduan',
  };

  const $ = (sel) => document.querySelector(sel);
  const $$ = (sel) => Array.from(document.querySelectorAll(sel));

  function showToast(msg) {
    const el = $('#toast');
    el.textContent = msg;
    el.classList.add('show');
    clearTimeout(el._t);
    el._t = setTimeout(() => el.classList.remove('show'), 3000);
  }

  function esc(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function formatAgo(sec) {
    if (sec === null || sec === undefined) return 'Belum ada data';
    if (sec < 60) return `${sec} dtk lalu`;
    if (sec < 3600) return `${Math.floor(sec / 60)} mnt lalu`;
    if (sec < 86400) return `${Math.floor(sec / 3600)} jam lalu`;
    return `${Math.floor(sec / 86400)} hari lalu`;
  }

  function variantLabel(v) {
    if (v === 'esp32_touch') return 'ESP32 Touch';
    if (v === 'esp32_standalone') return 'ESP32 Standalone';
    return 'Perangkat Lain';
  }

  const csrfToken = $('meta[name="csrf-token"]').content;

  async function api(url, options = {}) {
    const res = await fetch(url, {
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken, ...(options.headers || {}) },
      ...options,
    });
    if (res.status === 401) {
      window.location.href = 'login.php';
      throw new Error('Sesi berakhir. Silakan login kembali.');
    }
    const data = await res.json().catch(() => ({ ok: false, error: 'Respons server bukan JSON valid.' }));
    if (!res.ok || data.ok === false) {
      const err = new Error(data.error || `HTTP ${res.status}`);
      err.payload = data;
      throw err;
    }
    return data;
  }

  // ================= NAVIGASI TAB =================
  function switchTab(tab) {
    state.activeTab = tab;
    $$('.nav-item').forEach((b) => b.classList.toggle('active', b.dataset.tab === tab));
    $$('.tab-panel').forEach((p) => p.classList.toggle('active', p.id === `tab-${tab}`));
    $('#pageTitle').textContent = tabTitles[tab] || 'Dashboard';
    $('#sidebar').classList.remove('open');

    if (tab === 'history') loadHistory();
    if (tab === 'alerts') loadAlerts();
    if (tab === 'rooms') loadRoomsTable();
    if (tab === 'settings') loadSettings();
  }

  $$('.nav-item').forEach((btn) => {
    btn.addEventListener('click', () => switchTab(btn.dataset.tab));
  });

  $('#menuToggle').addEventListener('click', () => {
    $('#sidebar').classList.toggle('open');
  });

  // ================= DASHBOARD REALTIME =================
  async function loadDashboard() {
    try {
      const data = await api('api/dashboard.php');
      $('#setupBanner').style.display = 'none';

      state.rooms = data.rooms || [];
      state.settings = data.settings || {};

      $('#brandSiteName').textContent = data.settings.site_name || 'ThermoGuard IoT';
      $('#institutionSubtitle').textContent = data.settings.institution_name || '';
      $('#serverClock').textContent = (data.server_time || '').split(' ')[1] || '--:--:--';

      const s = data.summary;
      $('#kpiOnline').textContent = `${s.online_rooms} / ${s.total_rooms}`;
      $('#kpiTotalRooms').textContent = `${s.offline_rooms} perangkat offline`;
      $('#kpiAvgTemp').textContent = s.avg_temp !== null ? `${s.avg_temp} °C` : '--';
      $('#kpiAvgHumi').textContent = s.avg_humi !== null ? `${s.avg_humi} %` : '--';
      $('#kpiAlerts').textContent = s.active_alerts;
      $('#kpiAlerts').style.color = s.active_alerts > 0 ? 'var(--red)' : 'var(--green)';
      $('#kpiScheduleInfo').textContent = `Jadwal log: ${data.settings.schedule_times || '-'}`;

      const badge = $('#navAlertBadge');
      if (s.active_alerts > 0) {
        badge.style.display = 'inline-block';
        badge.textContent = s.active_alerts;
      } else {
        badge.style.display = 'none';
      }

      // Banner alert aktif
      const banner = $('#activeAlertBanner');
      if (data.active_alerts && data.active_alerts.length > 0) {
        const first = data.active_alerts[0];
        const extra = data.active_alerts.length > 1 ? ` (+${data.active_alerts.length - 1} peringatan lainnya)` : '';
        banner.style.display = 'block';
        banner.innerHTML = `
          <div class="alert-banner">
            <div>
              <div class="alert-banner-title">Peringatan Aktif!</div>
              <div class="alert-banner-text">${esc(first.message)}${esc(extra)}</div>
            </div>
            <button class="btn btn-danger btn-sm" id="btnGoAlerts">Lihat Semua Alert</button>
          </div>
        `;
        $('#btnGoAlerts').addEventListener('click', () => switchTab('alerts'));
      } else {
        banner.style.display = 'none';
      }

      renderRoomCards(state.rooms);
      populateRoomSelects(state.rooms);
    } catch (err) {
      if (err.payload && err.payload.needs_install) {
        $('#setupBanner').style.display = 'block';
        $('#setupErrorText').textContent = err.message;
      } else {
        showToast(err.message);
      }
    }
  }

  function renderRoomCards(rooms) {
    const grid = $('#roomsGrid');
    if (!rooms.length) {
      grid.innerHTML = `<div class="card">Belum ada ruangan terdaftar. Tambahkan ruangan melalui tab <strong>Ruangan &amp; Perangkat</strong>.</div>`;
      return;
    }

    grid.innerHTML = rooms.map((r) => {
      const st = r.status;
      const cardClass = ['ALERT', 'SENSOR_ERROR'].includes(st.overall) ? 'state-alert' : (!st.is_online ? 'state-offline' : '');
      const statusBadge = st.is_online
        ? (st.overall === 'SENSOR_ERROR'
          ? '<span class="pill pill-red">SENSOR ERROR</span>'
          : st.overall === 'ALERT'
          ? '<span class="pill pill-red">PERINGATAN</span>'
          : '<span class="pill pill-green">ONLINE &bull; NORMAL</span>')
        : '<span class="pill pill-gray">OFFLINE</span>';

      const tempText = st.sensor_ok && r.last_temp !== null ? `${r.last_temp.toFixed(1)}°C` : '--';
      const humiText = st.sensor_ok && r.last_humi !== null ? `${r.last_humi.toFixed(1)}%` : '--';

      const tempWarn = st.temp_status === 'HIGH' || st.temp_status === 'LOW';
      const humiWarn = st.humi_status === 'HIGH' || st.humi_status === 'LOW';

      const tempPct = r.last_temp !== null ? Math.max(0, Math.min(100, ((r.last_temp - 10) / 35) * 100)) : 0;
      const humiPct = r.last_humi !== null ? Math.max(0, Math.min(100, r.last_humi)) : 0;
      const tempBarColor = tempWarn ? 'var(--red)' : 'var(--primary)';
      const humiBarColor = humiWarn ? 'var(--amber)' : 'var(--blue)';

      const rssiText = r.last_rssi !== null ? `${r.last_rssi} dBm` : '-';
      const offsetNote = (r.offset_temp !== 0 || r.offset_humi !== 0)
        ? `Offset: ${r.offset_temp >= 0 ? '+' : ''}${r.offset_temp}°C / ${r.offset_humi >= 0 ? '+' : ''}${r.offset_humi}%`
        : '';

      return `
        <div class="room-card ${cardClass}">
          <div class="room-header">
            <div>
              <div class="room-name">${esc(r.name)}</div>
              <div class="room-code">${esc(r.code)} &bull; ${esc(r.sensor_type)}${r.is_simulated ? ' &bull; <strong>SIMULASI</strong>' : ''}</div>
            </div>
            ${statusBadge}
          </div>

          <div class="metrics-row">
            <div class="metric-box ${tempWarn ? 'warn' : ''}">
              <div class="metric-label">Suhu</div>
              <div class="metric-val" style="color:${tempWarn ? 'var(--red)' : 'var(--text)'};">${tempText}</div>
              <div class="metric-range">Batas: ${r.temp_min}–${r.temp_max}°C</div>
              <div class="meter"><div class="meter-fill" style="width:${tempPct}%;background:${tempBarColor};"></div></div>
            </div>
            <div class="metric-box ${humiWarn ? 'warn' : ''}">
              <div class="metric-label">Kelembaban</div>
              <div class="metric-val" style="color:${humiWarn ? 'var(--amber)' : 'var(--text)'};">${humiText}</div>
              <div class="metric-range">Batas: ${r.humi_min}–${r.humi_max}%</div>
              <div class="meter"><div class="meter-fill" style="width:${humiPct}%;background:${humiBarColor};"></div></div>
            </div>
          </div>

          <div class="room-meta">
            <div>
              <span class="pill pill-blue">${esc(variantLabel(r.device_variant))}</span>
              ${offsetNote ? `<span style="margin-left:6px;">${esc(offsetNote)}</span>` : ''}
            </div>
            <div>WiFi: ${esc(rssiText)} &bull; ${esc(formatAgo(st.seconds_ago))}</div>
          </div>
        </div>
      `;
    }).join('');
  }

  function populateRoomSelects(rooms) {
    ['#histRoom', '#repRoom'].forEach((sel) => {
      const el = $(sel);
      if (!el) return;
      const prev = el.value;
      const opts = ['<option value="0">Semua Ruangan</option>']
        .concat(rooms.map((r) => `<option value="${r.id}">${esc(r.name)} (${esc(r.code)})</option>`));
      el.innerHTML = opts.join('');
      if (prev) el.value = prev;
    });
  }

  // ================= GRAFIK & RIWAYAT =================
  async function loadHistory() {
    const roomId = $('#histRoom').value || '0';
    const mode = $('#histMode').value || 'readings';
    const from = $('#histFrom').value;
    const to = $('#histTo').value;

    try {
      const data = await api(`api/history.php?room_id=${roomId}&mode=${mode}&from=${from}&to=${to}`);
      const st = data.stats;
      $('#statTemp').textContent = st.count ? `${st.temp_min}° / ${st.temp_avg}° / ${st.temp_max}°C` : '-';
      $('#statHumi').textContent = st.count ? `${st.humi_min}% / ${st.humi_avg}% / ${st.humi_max}%` : '-';
      $('#statCount').textContent = st.count;
      const notice = $('#historyNotice');
      notice.style.display = data.truncated ? 'block' : 'none';
      notice.textContent = data.truncated
        ? `Grafik memuat ${data.rows.length} data terbaru dari ${st.count}. Persempit tanggal atau pilih satu ruangan.`
        : '';

      renderHistoryTable(mode, data.rows);
      renderHistoryChart(mode, data.rows);
    } catch (err) {
      showToast(err.message);
    }
  }

  function renderHistoryTable(mode, rows) {
    const head = $('#historyTableHead');
    const body = $('#historyTableBody');

    if (mode === 'scheduled') {
      head.innerHTML = '<tr><th>Tanggal</th><th>Jadwal</th><th>Ruangan</th><th>Suhu (°C)</th><th>Kelembaban (%)</th><th>Status</th><th>Tercatat</th></tr>';
      body.innerHTML = rows.length
        ? rows.map((r) => `
            <tr>
              <td>${esc(r.log_date)}</td>
              <td><strong>${esc(r.schedule_slot)}</strong></td>
              <td>${esc(r.room_name)}</td>
              <td>${Number(r.temperature).toFixed(1)} °C</td>
              <td>${Number(r.humidity).toFixed(1)} %</td>
              <td><span class="pill ${r.status === 'NORMAL' ? 'pill-green' : 'pill-red'}">${esc(r.status)}</span></td>
              <td>${esc(r.recorded_at)}</td>
            </tr>
          `).join('')
        : '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);">Belum ada data jadwal pada rentang tanggal ini.</td></tr>';
    } else {
      head.innerHTML = '<tr><th>Waktu</th><th>Ruangan</th><th>Suhu (°C)</th><th>Kelembaban (%)</th><th>Sinyal WiFi</th></tr>';
      body.innerHTML = rows.length
        ? rows.slice().reverse().slice(0, 200).map((r) => `
            <tr>
              <td>${esc(r.recorded_at)}</td>
              <td>${esc(r.room_name)}${Number(r.is_simulated) ? ' (simulasi)' : ''}</td>
              <td>${Number(r.temperature).toFixed(1)} °C</td>
              <td>${Number(r.humidity).toFixed(1)} %</td>
              <td>${r.rssi !== null ? `${r.rssi} dBm` : '-'}</td>
            </tr>
          `).join('')
        : '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);">Belum ada data pembacaan pada rentang tanggal ini.</td></tr>';
    }
  }

  function renderHistoryChart(mode, rows) {
    const canvas = $('#historyChart');
    if (typeof window.Chart === 'undefined') {
      return;
    }
    if (state.chart) {
      state.chart.destroy();
    }

    const toMs = (str) => new Date(str.replace(' ', 'T')).getTime();
    const colors = ['#0f766e', '#c2410c', '#6d28d9', '#0284c7', '#be185d', '#4d7c0f', '#92400e', '#334155'];
    const maxGap = Math.max(15, 3 * (Number(state.settings.log_interval_min) || 5)) * 60000;

    const byRoom = new Map();
    rows.forEach((r) => {
      if (!byRoom.has(r.room_id)) byRoom.set(r.room_id, { name: r.room_name, points: [] });
      const x = toMs(mode === 'scheduled' ? `${r.log_date} ${r.schedule_slot}:00` : r.recorded_at);
      byRoom.get(r.room_id).points.push({ x, t: Number(r.temperature), h: Number(r.humidity) });
    });

    const multi = byRoom.size > 1;
    const datasets = [];
    [...byRoom.values()].forEach((room, i) => {
      const temp = [];
      const humi = [];
      let last = null;
      room.points.sort((a, b) => a.x - b.x).forEach((p) => {
        // Putuskan garis saat perangkat lama tidak mengirim data
        if (mode === 'readings' && last !== null && p.x - last > maxGap) {
          temp.push({ x: last + 1, y: null });
          humi.push({ x: last + 1, y: null });
        }
        temp.push({ x: p.x, y: p.t });
        humi.push({ x: p.x, y: p.h });
        last = p.x;
      });
      const color = colors[i % colors.length];
      const base = { borderWidth: 2, tension: 0, pointRadius: room.points.length > 100 ? 0 : 3 };
      datasets.push({
        ...base,
        label: multi ? `${room.name} (°C)` : 'Suhu (°C)',
        data: temp,
        borderColor: color,
        backgroundColor: color,
        yAxisID: 'yTemp',
      });
      datasets.push({
        ...base,
        label: multi ? `${room.name} (%)` : 'Kelembaban (%)',
        data: humi,
        borderColor: multi ? color : '#0284c7',
        backgroundColor: multi ? color : '#0284c7',
        borderDash: [5, 4],
        yAxisID: 'yHumi',
        hidden: multi, // klik legenda untuk menampilkan
      });
    });

    const fmtTime = (ms) => new Date(ms).toLocaleString('id-ID', {
      day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit',
    });

    state.chart = new Chart(canvas, {
      type: 'line',
      data: { datasets },
      options: {
        responsive: true,
        maintainAspectRatio: false,
        animation: false,
        interaction: { mode: 'nearest', axis: 'x', intersect: false },
        plugins: { tooltip: { callbacks: { title: (items) => (items.length ? fmtTime(items[0].parsed.x) : '') } } },
        scales: {
          x: { type: 'linear', ticks: { maxTicksLimit: 8, maxRotation: 0, callback: (v) => fmtTime(v) } },
          yTemp: { type: 'linear', position: 'left', title: { display: true, text: 'Suhu (°C)' } },
          yHumi: {
            type: 'linear', position: 'right', display: 'auto',
            grid: { drawOnChartArea: false }, title: { display: true, text: 'Kelembaban (%)' },
          },
        },
      },
    });
  }

  // ================= ALERTS =================
  const alertLabels = {
    'TEMPERATURE:HIGH': 'Suhu tinggi',
    'TEMPERATURE:LOW': 'Suhu rendah',
    'HUMIDITY:HIGH': 'Kelembaban tinggi',
    'HUMIDITY:LOW': 'Kelembaban rendah',
    'CONNECTION:OFFLINE': 'Perangkat offline',
    'SENSOR:ERROR': 'Sensor rusak',
  };

  async function loadAlerts() {
    const status = $('#alertFilter').value || 'all';
    try {
      const data = await api(`api/alerts.php?status=${status}`);
      const body = $('#alertsTableBody');
      body.innerHTML = data.alerts.length
        ? data.alerts.map((a) => `
            <tr>
              <td>${esc(a.created_at)}</td>
              <td><strong>${esc(a.room_name)}</strong></td>
              <td>${esc(alertLabels[`${a.metric}:${a.alert_type}`] || a.metric)}</td>
              <td>${a.measured_value !== null ? `${Number(a.measured_value).toFixed(1)} / batas ${Number(a.threshold_value).toFixed(1)}` : '-'}</td>
              <td>${esc(a.message)}</td>
              <td>${a.resolved_at
                ? `<span class="pill pill-green">Normal</span><div style="font-size:11px;color:var(--text-muted);">${esc(a.resolved_at)}</div>`
                : '<span class="pill pill-red">Berlangsung</span>'}</td>
              <td>${a.is_acknowledged == 0
                ? `<button class="btn btn-secondary btn-sm" data-ack="${a.id}">Tandai Dilihat</button>`
                : 'Dilihat'}</td>
            </tr>
          `).join('')
        : '<tr><td colspan="7" style="text-align:center;color:var(--text-muted);">Tidak ada data peringatan.</td></tr>';

      body.querySelectorAll('[data-ack]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          await api('api/alerts.php', { method: 'POST', body: JSON.stringify({ id: Number(btn.dataset.ack) }) });
          showToast('Peringatan ditandai dilihat.');
          loadAlerts();
          loadDashboard();
        });
      });
    } catch (err) {
      showToast(err.message);
    }
  }

  $('#alertFilter').addEventListener('change', loadAlerts);
  $('#btnAckAll').addEventListener('click', async () => {
    try {
      await api('api/alerts.php', { method: 'POST', body: JSON.stringify({ action: 'ack_all' }) });
      showToast('Semua peringatan ditandai dilihat.');
      loadAlerts();
      loadDashboard();
    } catch (err) {
      showToast(err.message);
    }
  });

  // ================= MANAJEMEN RUANGAN =================
  async function loadRoomsTable() {
    try {
      const data = await api('api/rooms.php');
      const body = $('#roomsTableBody');
      body.innerHTML = data.rooms.map((r) => `
        <tr>
          <td><code>${esc(r.code)}</code></td>
          <td><strong>${esc(r.name)}</strong><div style="font-size:11px;color:var(--text-muted);">${esc(r.description)}</div></td>
          <td><span class="pill pill-blue">${esc(variantLabel(r.device_variant))}</span></td>
          <td>${esc(r.sensor_type)}</td>
          <td>${r.temp_min} – ${r.temp_max} °C</td>
          <td>${r.humi_min} – ${r.humi_max} %</td>
          <td>${esc(r.last_ip || '-')}<div style="font-size:11px;color:var(--text-muted);">${esc(r.firmware_version || '')}</div></td>
          <td style="white-space:nowrap;">
            <button class="btn btn-secondary btn-sm" data-edit='${esc(JSON.stringify(r))}'>Edit</button>
            <button class="btn btn-danger btn-sm" data-del="${r.id}" data-name="${esc(r.name)}">Hapus</button>
          </td>
        </tr>
      `).join('');

      body.querySelectorAll('[data-edit]').forEach((btn) => {
        btn.addEventListener('click', () => openRoomModal(JSON.parse(btn.dataset.edit)));
      });
      body.querySelectorAll('[data-del]').forEach((btn) => {
        btn.addEventListener('click', async () => {
          if (!confirm(`Hapus ruangan "${btn.dataset.name}" beserta seluruh riwayatnya?`)) return;
          await api(`api/rooms.php?id=${btn.dataset.del}`, { method: 'DELETE' });
          showToast('Ruangan dihapus.');
          loadRoomsTable();
          loadDashboard();
        });
      });
    } catch (err) {
      showToast(err.message);
    }
  }

  function openRoomModal(room = null) {
    $('#roomModalTitle').textContent = room ? 'Edit Ruangan' : 'Tambah Ruangan Baru';
    $('#roomId').value = room ? room.id : '';
    $('#roomCode').value = room ? room.code : '';
    $('#roomName').value = room ? room.name : '';
    $('#roomVariant').value = room ? room.device_variant : 'esp32_touch';
    $('#roomSensor').value = room ? room.sensor_type : 'DHT22';
    $('#roomTempMin').value = room ? room.temp_min : 18.0;
    $('#roomTempMax').value = room ? room.temp_max : 25.0;
    $('#roomHumiMin').value = room ? room.humi_min : 40.0;
    $('#roomHumiMax').value = room ? room.humi_max : 65.0;
    $('#roomDesc').value = room ? room.description : '';
    $('#roomModal').classList.add('open');
  }

  function closeRoomModal() {
    $('#roomModal').classList.remove('open');
  }

  $('#btnAddRoom').addEventListener('click', () => openRoomModal(null));
  $('#btnCloseRoomModal').addEventListener('click', closeRoomModal);
  $('#btnCancelRoom').addEventListener('click', closeRoomModal);

  $('#roomForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const fd = new FormData(e.target);
    const payload = Object.fromEntries(fd.entries());
    const isEdit = Boolean(payload.id);
    try {
      await api('api/rooms.php', {
        method: isEdit ? 'PUT' : 'POST',
        body: JSON.stringify(payload),
      });
      closeRoomModal();
      showToast(isEdit ? 'Ruangan diperbarui.' : 'Ruangan ditambahkan.');
      loadRoomsTable();
      loadDashboard();
    } catch (err) {
      showToast(err.message);
    }
  });

  // ================= LAPORAN & EKSPOR =================
  $('#btnExportCsv').addEventListener('click', () => {
    const q = new URLSearchParams({
      room_id: $('#repRoom').value || '0',
      mode: $('#repMode').value || 'scheduled',
      from: $('#repFrom').value,
      to: $('#repTo').value,
    });
    window.location.href = `api/export.php?${q.toString()}`;
  });

  $('#btnPrintPdf').addEventListener('click', () => {
    const q = new URLSearchParams({
      room_id: $('#repRoom').value || '0',
      mode: $('#repMode').value || 'scheduled',
      from: $('#repFrom').value,
      to: $('#repTo').value,
    });
    window.open(`report_print.php?${q.toString()}`, '_blank');
  });

  // ================= PENGATURAN =================
  async function loadSettings() {
    try {
      const data = await api('api/settings.php');
      const form = $('#settingsForm');
      Object.entries(data.settings).forEach(([k, v]) => {
        const input = form.querySelector(`[name="${k}"]`);
        if (input) input.value = v;
      });
    } catch (err) {
      showToast(err.message);
    }
  }

  $('#settingsForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = Object.fromEntries(new FormData(e.target).entries());
    try {
      await api('api/settings.php', { method: 'POST', body: JSON.stringify(payload) });
      showToast('Pengaturan sistem berhasil disimpan.');
      loadDashboard();
    } catch (err) {
      showToast(err.message);
    }
  });

  // ================= TOMBOL TOPBAR & INIT =================
  $('#btnLoadHistory').addEventListener('click', loadHistory);
  $('#btnRefresh').addEventListener('click', () => {
    loadDashboard();
    if (state.activeTab === 'history') loadHistory();
    if (state.activeTab === 'alerts') loadAlerts();
    if (state.activeTab === 'rooms') loadRoomsTable();
    showToast('Data diperbarui.');
  });

  $('#btnSimulate').addEventListener('click', async () => {
    try {
      const res = await api('api/simulate.php', { method: 'POST' });
      showToast(res.message);
      loadDashboard();
      if (state.activeTab === 'history') loadHistory();
    } catch (err) {
      showToast(err.message);
    }
  });

  // Set default tanggal hari ini dan 7 hari terakhir
  const today = new Date();
  const fmtDate = (d) => [d.getFullYear(), d.getMonth() + 1, d.getDate()].map((n) => String(n).padStart(2, '0')).join('-');
  const weekAgo = new Date(today.getTime() - 6 * 86400000);

  $('#histFrom').value = fmtDate(weekAgo);
  $('#histTo').value = fmtDate(today);
  $('#repFrom').value = fmtDate(weekAgo);
  $('#repTo').value = fmtDate(today);

  loadDashboard();
  setInterval(() => {
    if (state.activeTab === 'realtime') {
      loadDashboard();
    }
  }, 5000);
})();
