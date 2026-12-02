(() => {
  const scanner = document.querySelector('#view-scanner');
  const range = document.querySelector('#activity-range');
  const csv = document.querySelector('#activity-csv');
  const chart = document.querySelector('#activity-chart');
  const chartDays = document.querySelector('#activity-chart-days');
  const axis = document.querySelector('#activity-axis');
  const status = document.querySelector('#activity-status');
  const selectedDay = document.querySelector('#activity-selected-day');
  const seriesButtons = [...document.querySelectorAll('[data-series]')];
  const series = { scans: 'Scans', blogs: 'Blogs', downloads: 'Downloads' };
  const enabled = new Set(Object.keys(series));
  const number = new Intl.NumberFormat('en-IN');
  const shortDate = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', timeZone: 'UTC' });
  const longDate = new Intl.DateTimeFormat('en-IN', { day: 'numeric', month: 'short', weekday: 'short', timeZone: 'UTC' });
  const formatDate = (date, formatter = shortDate) => formatter.format(new Date(date + 'T00:00:00Z'));
  const formatCount = count => count === null ? '—' : number.format(count);
  let report;
  let signature = '';
  let selectedDate;
  let request;

  function daySummary(day) {
    return Object.entries(series).map(([key, name]) =>
      name + ': ' + (day[key] === null ? 'not tracked' : formatCount(day[key]))).join(' · ');
  }

  function selectDay(day) {
    selectedDate = day.date;
    for (const button of chartDays.querySelectorAll('button')) {
      button.setAttribute('aria-pressed', String(button.dataset.date === day.date));
    }
    selectedDay.textContent = formatDate(day.date, longDate) + ' — ' + daySummary(day);
  }

  function renderChart() {
    const { days } = report;
    const keys = [...enabled];
    const peak = Math.max(0, ...days.flatMap(day => keys.map(key => day[key] ?? 0)));
    const step = Math.max(1, Math.ceil(peak / 4));
    axis.replaceChildren(...Array.from({ length: 5 }, (_, index) => {
      const tick = document.createElement('span');
      tick.textContent = number.format((4 - index) * step);
      return tick;
    }));
    chartDays.style.setProperty('--day-count', days.length);
    chartDays.style.setProperty('--day-width', days.length === 7 ? '42px' : '24px');
    const buttons = days.map((day, index) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'production-day';
      button.dataset.date = day.date;
      button.setAttribute('aria-label', formatDate(day.date, longDate) + ': ' + daySummary(day));

      const bars = document.createElement('span');
      bars.className = 'production-bars';
      bars.setAttribute('aria-hidden', 'true');
      for (const key of keys) {
        const bar = document.createElement('span');
        bar.className = 'production-bar';
        bar.dataset.metric = key;
        if (day[key] > 0) bar.style.height = (day[key] / (step * 4) * 100) + '%';
        bars.append(bar);
      }
      const label = document.createElement('span');
      label.className = 'production-day-label';
      if (days.length === 7 || index % Math.ceil(days.length / 7) === 0 || index === days.length - 1) {
        label.textContent = formatDate(day.date);
      }
      button.append(bars, label);
      button.addEventListener('click', () => selectDay(day));
      return button;
    });
    const focusedDate = chartDays.contains(document.activeElement) ? document.activeElement.dataset.date : null;
    chartDays.replaceChildren(...buttons);
    chart.hidden = false;
    selectDay(days.find(day => day.date === selectedDate) ?? days.at(-1));
    if (focusedDate) buttons.find(button => button.dataset.date === focusedDate)?.focus();
  }

  function renderReport() {
    const today = report.days.at(-1);
    for (const card of document.querySelectorAll('.production-total')) {
      const metric = card.dataset.metric;
      card.querySelector('[data-period-total]').textContent = formatCount(report.totals[metric]);
      card.querySelector('[data-today-total]').textContent = 'Today: ' + formatCount(today[metric]) + ' · Last ' + range.value + ' days';
    }
    const sources = { blog: 'Blog downloads', scan: 'Scan exports', youtube: 'YouTube exports' };
    document.querySelector('#activity-downloads').replaceChildren(...Object.entries(sources).map(([key, name]) => {
      const count = report.download_sources[key];
      const row = document.createElement('div');
      row.className = 'production-download-row';
      const label = document.createElement('span');
      label.textContent = name;
      const total = document.createElement('strong');
      total.textContent = number.format(count);
      const track = document.createElement('span');
      track.className = 'production-download-track';
      track.setAttribute('aria-hidden', 'true');
      const fill = document.createElement('span');
      fill.style.width = (count / Math.max(1, report.totals.downloads) * 100) + '%';
      track.append(fill);
      row.append(label, total, track);
      return row;
    }));
    document.querySelector('#activity-tracking-note').textContent =
      'Downloads served since ' + formatDate(report.downloads_since) + '. Earlier dates show —.';
    document.querySelector('#activity-table-body').replaceChildren(...[...report.days].reverse().map(day => {
      const row = document.createElement('tr');
      const date = document.createElement('th');
      date.scope = 'row';
      date.textContent = formatDate(day.date, longDate);
      row.append(date);
      for (const metric of Object.keys(series)) row.insertCell().textContent = formatCount(day[metric]);
      return row;
    }));
    renderChart();
  }

  async function refresh() {
    if (scanner.classList.contains('hidden') || document.hidden) return;
    if (request) return;
    const days = range.value;
    csv.href = 'api.php?action=activity_report&days=' + days + '&format=csv';
    const controller = new AbortController();
    request = controller;
    try {
      const res = await fetch('api.php?action=activity_report&days=' + days, { cache: 'no-store', signal: controller.signal });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Could not load daily activity.');
      if (range.value !== days) return;
      status.hidden = true;
      const nextSignature = JSON.stringify(data);
      if (signature !== nextSignature) {
        report = data;
        signature = nextSignature;
        renderReport();
      }
    } catch (error) {
      if (error.name === 'AbortError') return;
      status.textContent = 'Could not load daily activity. Trying again shortly.';
      status.hidden = false;
    } finally {
      if (request === controller) request = null;
    }
  }

  range.addEventListener('change', () => {
    request?.abort();
    request = null;
    refresh();
  });
  for (const button of seriesButtons) {
    button.addEventListener('click', () => {
      const seriesKey = button.dataset.series;
      if (enabled.has(seriesKey)) {
        if (enabled.size === 1) return;
        enabled.delete(seriesKey);
      } else {
        enabled.add(seriesKey);
      }
      button.setAttribute('aria-pressed', String(enabled.has(seriesKey)));
      if (report) renderChart();
    });
  }
  window.addEventListener('blog-maker:activity', refresh);
  document.addEventListener('visibilitychange', refresh);
  setInterval(refresh, 15000);
  refresh();
})();
