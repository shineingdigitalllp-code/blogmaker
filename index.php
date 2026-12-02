<?php require_once __DIR__ . '/blog_types.php'; ?>
<!doctype html>
<html lang="en" data-theme="light">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Blog Maker</title>
  <meta name="theme-color" content="#171630">
  <meta name="apple-mobile-web-app-title" content="Blog Maker">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="icon" href="assets/blog-maker.svg" type="image/svg+xml">
  <link rel="apple-touch-icon" href="assets/blog-maker-192.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.min.css">
  <link rel="stylesheet" href="assets/app.css?v=<?= filemtime(__DIR__ . '/assets/app.css') ?>">
</head>
<body>

<div class="app-layout">

  <!-- SIDEBAR -->
  <aside class="sidebar" id="workspace-sidebar">
    <div class="sidebar-top">
      <div class="app-brand">
        <img class="app-icon" src="assets/blog-maker.svg" width="39" height="39" alt="">
        <div class="app-brand-text">
          <strong>Blog Maker</strong>
          <span>by Shineing Digital</span>
        </div>
      </div>
    </div>

    <nav class="sidebar-nav" aria-label="Workspace">
      <span class="nav-section-label">WORKSPACE</span>
      <button class="nav-item active" data-view="scanner" aria-current="page">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="9" cy="9" r="5.5"></circle><path d="M15.5 15.5l2.5 2.5"></path>
        </svg>
        <span>Scanner</span>
      </button>
      <button class="nav-item" data-view="sites">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="10" cy="10" r="7"/><path d="M10 6v4.5l3 1.5"/>
        </svg>
        <span>History</span>
        <span class="nav-badge" id="nav-badge">0</span>
      </button>
      <button class="nav-item" data-view="youtube">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
          <rect x="2" y="4" width="16" height="12" rx="3"/><path d="m8 7 5 3-5 3z"/>
        </svg>
        <span>YouTube Search</span>
      </button>
      <button class="nav-item" data-view="results">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
          <path d="M4 6h12M4 10h8M4 14h5"/>
        </svg>
        <span>Results</span>
      </button>
      <button class="nav-item" data-view="blogs">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <rect x="4" y="3" width="12" height="14" rx="2"/><path d="M7 7h6M7 10h6M7 13h4"/>
        </svg>
        <span>Saved Blogs</span>
      </button>
      <button class="nav-item" data-view="createblog">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
          <rect x="3" y="3" width="14" height="14" rx="3"/><path d="M7 10h6m-3-3v6"/>
        </svg>
        <span>Create Blog</span>
      </button>
      <button class="nav-item" data-view="quicklinks">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
          <path d="M11 2L4 11h5l-1 7 7-9h-5l1-7z"/>
        </svg>
        <span>Quick Links</span>
        <span class="nav-badge" id="quick-badge">0</span>
      </button>
      <button class="nav-item" data-view="quickkeywords">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">
          <path d="M3 3h6l8 8-6 6-8-8V3z"/><circle cx="6.5" cy="6.5" r="1"/>
        </svg>
        <span>Quick Keywords</span>
        <span class="nav-badge" id="quick-keyword-badge">0</span>
      </button>
      <button class="nav-item" data-view="settings">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true">
          <path d="M3 5h14M3 10h14M3 15h14"/><circle cx="7" cy="5" r="2" fill="var(--sidebar-bg)"/><circle cx="13" cy="10" r="2" fill="var(--sidebar-bg)"/><circle cx="8" cy="15" r="2" fill="var(--sidebar-bg)"/>
        </svg>
        <span>Settings</span>
      </button>
    </nav>

    <div class="sidebar-footer"><span class="workspace-dot" aria-hidden="true"></span> Local workspace</div>
  </aside>
  <div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>

  <!-- MAIN CONTENT -->
  <div class="main-area">

    <!-- TOP BAR -->
    <header class="topbar">
      <div class="topbar-left">
        <button type="button" class="topbar-icon-btn" id="sidebar-toggle" aria-label="Toggle sidebar" title="Toggle sidebar" aria-controls="workspace-sidebar">
          <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
            <rect x="2" y="2" width="12" height="12" rx="2.5"/>
            <path d="M6 2v12"/>
          </svg>
        </button>
        <div class="topbar-breadcrumb">
          <span class="breadcrumb-app">Blog Maker</span>
          <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M5.5 3l5 5-5 5"/></svg>
          <span class="breadcrumb-current" id="breadcrumb-current">Scanner</span>
        </div>
        <button type="button" class="topbar-icon-btn" id="page-refresh" aria-label="Refresh page" title="Refresh page">
          <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M13.5 6a5.75 5.75 0 1 0 0 4M13.5 2.5V6H10"/>
          </svg>
        </button>
      </div>
      <button class="btn-ghost install-app" id="install-app" type="button" aria-label="Install app">
        <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <path d="M10 2.5v9m-3-3 3 3 3-3M3.5 12.5v3a2 2 0 0 0 2 2h9a2 2 0 0 0 2-2v-3"/>
        </svg>
        <span>Install app</span>
      </button>
    </header>

    <!-- PAGE CONTENT -->
    <main class="page-content">

      <!-- SCANNER VIEW -->
      <div class="view" id="view-scanner">
        <h1 class="sr-only">Scanner</h1>
        <div class="production-totals" aria-label="Production totals">
          <section class="card production-total" data-metric="scans">
            <h2>Scans submitted</h2>
            <strong data-period-total>—</strong>
            <p data-today-total>Today: —</p>
          </section>
          <section class="card production-total" data-metric="blogs">
            <h2>Blogs created</h2>
            <strong data-period-total>—</strong>
            <p data-today-total>Today: —</p>
          </section>
          <section class="card production-total" data-metric="downloads">
            <h2>Downloads</h2>
            <strong data-period-total>—</strong>
            <p data-today-total>Today: —</p>
          </section>
        </div>

        <div class="scanner-workspace">
        <!-- Scan Form -->
        <section class="card scan-card scanner-setup" aria-labelledby="scanner-setup-heading">
          <div class="scan-setup-header">
            <span class="scan-setup-icon" aria-hidden="true">
              <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><circle cx="8.5" cy="8.5" r="4.5"/><path d="m12 12 4 4M8.5 6.5v4M6.5 8.5h4"/></svg>
            </span>
            <div>
              <h2 class="scanner-section-heading" id="scanner-setup-heading">Start a website scan</h2>
              <p>Enter a URL or select saved sites to scan together.</p>
            </div>
          </div>
          <form id="scan-form">
            <div class="form-row scanner-fields">
              <div class="form-field flex-1 scanner-target">
                <label class="form-label" for="site-input">Target domain or URL</label>
                <div class="input-wrap">
                  <svg class="input-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="9" r="5.5"/><path d="M15.5 15.5l2.5 2.5"/></svg>
                  <input id="site-input" name="site" type="text" class="text-input" placeholder="e.g. example.com" autocomplete="off" inputmode="url" spellcheck="false" aria-describedby="scanner-selection-status">
                </div>
              </div>
              <div class="form-field flex-1">
                <label class="form-label" for="keyword-input">Keywords <span class="form-label-hint">(optional)</span></label>
                <div class="input-wrap">
                  <svg class="input-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h6l8 8-6 6-8-8V3z"/><circle cx="6.5" cy="6.5" r="1"/></svg>
                  <input id="keyword-input" name="keyword" type="text" class="text-input" placeholder="e.g. jobs, results, notification" autocomplete="off" maxlength="500" aria-describedby="scanner-keyword-hint">
                </div>
                <p class="scanner-field-hint" id="scanner-keyword-hint">Separate keywords with commas.</p>
              </div>
              <div class="form-field w-200">
                <label class="form-label" for="timeline">Time window</label>
                <div class="select-wrap">
                  <select id="timeline" name="hours" class="select-input">
                    <option value="0" selected>All time</option>
                    <option value="24">Last 24 hours</option>
                    <option value="72">Last 3 days</option>
                    <option value="168">Last 7 days</option>
                    <option value="720">Last 30 days</option>
                    <option value="custom">Custom date range</option>
                  </select>
                  <svg class="select-chevron" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M4 6l4 4 4-4"/></svg>
                </div>
              </div>
            </div>

            <div class="form-row scan-date-range hidden" id="scan-date-range">
              <div class="form-field">
                <label class="form-label" for="scan-date-from">Start date (UTC)</label>
                <input id="scan-date-from" class="select-input" type="date" min="1000-01-01" max="9999-12-31" disabled>
              </div>
              <div class="form-field">
                <label class="form-label" for="scan-date-to">End date (UTC)</label>
                <input id="scan-date-to" class="select-input" type="date" min="1000-01-01" max="9999-12-31" disabled>
              </div>
            </div>

            <div class="scanner-action-bar">
              <p class="scanner-field-hint" id="scanner-selection-status" role="status"></p>
              <button class="btn-primary" id="scan-button" type="submit">
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="9" r="5.5"/><path d="M15.5 15.5l2.5 2.5"/></svg>
                <span>Scan website</span>
              </button>
            </div>

            <div class="scanner-presets-panel">
            <!-- Keyword tags preview -->
            <div class="keyword-tags-row hidden" id="keyword-tags-row">
              <span class="presets-label">Active keywords</span>
              <div class="keyword-tags" id="keyword-tags"></div>
            </div>

            <!-- Quick links with checkboxes for multi-select -->
            <div class="form-presets scanner-saved-sites">
              <span class="presets-label">Saved sites</span>
              <span class="preset-list" id="preset-list"></span>
              <button type="button" class="btn-ghost hidden" id="scanner-clear-sites">Clear selection</button>
            </div>

            <!-- Quick keywords with checkboxes for multi-select -->
            <div class="form-presets">
              <span class="presets-label">Saved keywords</span>
              <span class="preset-list" id="keyword-preset-list"></span>
            </div>
            </div>
          </form>
        </section>

        <!-- Metrics -->
        <section class="card scanner-overview" aria-labelledby="scanner-overview-heading">
        <div class="scanner-overview-header">
          <h2 class="scanner-section-heading" id="scanner-overview-heading">Latest scan</h2>
          <span class="scanner-scan-state hidden" id="scanner-scan-state"></span>
        </div>
        <div class="metrics-grid">
          <div class="metric-card">
            <div class="metric-top">
              <span class="metric-label">Results found</span>
              <span class="metric-chip metric-chip-blue">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M3 2h10a1 1 0 011 1v10a1 1 0 01-1 1H3a1 1 0 01-1-1V3a1 1 0 011-1z"/><path d="M5 6h6M5 9h4"/></svg>
              </span>
            </div>
            <strong class="metric-value" id="metric-results">—</strong>
            <span class="metric-sub" id="metric-results-foot">No scan selected</span>
          </div>
          <div class="metric-card">
            <div class="metric-top">
              <span class="metric-label">Sitemaps checked</span>
              <span class="metric-chip metric-chip-purple">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="8" cy="3" r="1.5"/><circle cx="3" cy="13" r="1.5"/><circle cx="13" cy="13" r="1.5"/><path d="M8 4.5V8.5M4.2 11.8L7 9M11.8 11.8L9 9M4 9h8"/></svg>
              </span>
            </div>
            <strong class="metric-value" id="metric-sitemaps">—</strong>
            <span class="metric-sub">From site index &amp; robots.txt</span>
          </div>
          <div class="metric-card">
            <div class="metric-top">
              <span class="metric-label">Pages discovered</span>
              <span class="metric-chip metric-chip-green">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="8" cy="8" r="6"/><path d="M10.5 5.5l-4.5 5M5.5 5.5h5v5"/></svg>
              </span>
            </div>
            <strong class="metric-value" id="metric-discovered">—</strong>
            <span class="metric-sub">Before timeframe filter</span>
          </div>
          <div class="metric-card">
            <div class="metric-top">
              <span class="metric-label">Last scanned</span>
              <span class="metric-chip metric-chip-amber">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5"><circle cx="8" cy="8" r="6"/><path d="M8 5v3.5l2 2"/></svg>
              </span>
            </div>
            <strong class="metric-value metric-value-sm" id="metric-date">—</strong>
            <span class="metric-sub" id="metric-timeline">Choose a saved site</span>
          </div>
        </div>
        <button class="btn-ghost" id="scanner-open-results" type="button" disabled>View Results</button>
        </section>
        </div>

        <!-- Batch progress panel (shown during multi-site scan) -->
        <div class="batch-progress-panel hidden" id="batch-progress-panel">
          <div class="batch-progress-header">
            <div class="batch-progress-title">
              <span class="spinner"></span>
              <strong>Batch Scan in Progress</strong>
            </div>
            <button type="button" class="btn-danger" id="batch-stop-btn">
              <svg viewBox="0 0 16 16" fill="currentColor"><rect x="3.5" y="3.5" width="9" height="9" rx="1.5"/></svg>
              Stop all
            </button>
          </div>
          <div class="batch-progress-sites" id="batch-progress-sites"></div>
        </div>

        <section class="production-report" id="production-report" aria-labelledby="production-report-title">
          <div class="production-report-header">
            <div>
              <h2 id="production-report-title">Daily activity</h2>
              <p>Scans, new drafts and downloads by date · IST</p>
            </div>
            <div class="production-report-actions">
              <label class="production-range">
                <span>Period</span>
                <select id="activity-range" class="select-input">
                  <option value="7">Last 7 days</option>
                  <option value="14">Last 14 days</option>
                  <option value="30">Last 30 days</option>
                </select>
              </label>
              <a id="activity-csv" class="btn-ghost" href="api.php?action=activity_report&amp;days=7&amp;format=csv" download>Export CSV</a>
            </div>
          </div>
          <div class="production-report-grid">
            <section class="card production-chart-card" aria-label="Daily activity chart">
              <div class="production-legend" aria-label="Chart series">
                <button type="button" data-series="scans" aria-pressed="true"><span></span>Scans</button>
                <button type="button" data-series="blogs" aria-pressed="true"><span></span>Blogs</button>
                <button type="button" data-series="downloads" aria-pressed="true"><span></span>Downloads</button>
              </div>
              <p id="activity-status" class="production-chart-status" role="status">Loading daily activity…</p>
              <div class="production-chart-layout" id="activity-chart" hidden>
                <div class="production-axis" id="activity-axis" aria-hidden="true"></div>
                <div class="production-chart-scroll">
                  <div class="production-chart-days" id="activity-chart-days"></div>
                </div>
              </div>
              <p class="production-chart-day" id="activity-selected-day" aria-live="polite"></p>
            </section>
            <section class="card production-downloads" aria-labelledby="activity-download-title">
              <h3 id="activity-download-title">Download breakdown</h3>
              <div id="activity-downloads"></div>
              <p id="activity-tracking-note" class="production-tracking-note"></p>
            </section>
          </div>
          <details class="card production-table">
            <summary>Daily totals table</summary>
            <div class="production-table-scroll">
              <table>
                <thead><tr><th scope="col">Date</th><th scope="col">Scans submitted</th><th scope="col">Blogs created</th><th scope="col">Downloads</th></tr></thead>
                <tbody id="activity-table-body"></tbody>
              </table>
            </div>
          </details>
        </section>

      </div>

      <section class="view hidden" id="view-youtube">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">YouTube Search</h1>
            <p class="page-sub">Find public videos by keyword.</p>
          </div>
        </div>
        <div class="card scan-card">
          <form id="youtube-search-form">
            <div class="form-row">
              <div class="form-field flex-1">
                <label class="form-label" for="youtube-keyword">Keyword</label>
                <div class="input-wrap">
                  <input class="text-input" id="youtube-keyword" maxlength="200" placeholder="e.g. government jobs" required>
                </div>
              </div>
              <div class="form-field w-200">
                <label class="form-label" for="youtube-window">Time window</label>
                <div class="select-wrap">
                  <select id="youtube-window" class="select-input">
                    <option value="0">All time</option>
                    <option value="24">Last 24 hours</option>
                    <option value="72">Last 3 days</option>
                    <option value="168">Last 7 days</option>
                    <option value="720">Last 30 days</option>
                    <option value="custom">Custom date range</option>
                  </select>
                  <svg class="select-chevron" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M4 6l4 4 4-4"/></svg>
                </div>
              </div>
              <button class="btn-primary" type="submit">Search YouTube</button>
            </div>
            <div class="form-row scan-date-range hidden" id="youtube-range">
              <div class="form-field">
                <label class="form-label" for="youtube-from">Start date (UTC)</label>
                <input class="select-input" id="youtube-from" type="date" min="1000-01-01" max="9999-12-31" disabled>
              </div>
              <div class="form-field">
                <label class="form-label" for="youtube-to">End date (UTC)</label>
                <input class="select-input" id="youtube-to" type="date" min="1000-01-01" max="9999-12-31" disabled>
              </div>
            </div>
          </form>
        </div>
        <div class="results-actions results-toolbar youtube-toolbar">
          <div class="search-box">
            <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="m10 10 3 3"/></svg>
            <input id="youtube-filter" type="search" placeholder="Filter results…" aria-label="Filter YouTube results" disabled>
          </div>
          <button class="btn-ghost" id="youtube-xlsx" type="button" disabled>Export .xlsx</button>
          <button class="btn-ghost" id="youtube-txt" type="button" disabled>Export .txt</button>
          <button class="btn-danger" id="youtube-clear" type="button" disabled>Clear results</button>
        </div>
        <div class="card p0 table-card">
          <div class="table-wrap" tabindex="0" role="region" aria-label="YouTube search results">
            <table>
              <thead><tr><th class="col-idx">#</th><th>Video title</th><th>URL</th><th class="col-date">Published (UTC)</th></tr></thead>
              <tbody id="youtube-results"></tbody>
            </table>
          </div>
          <div class="table-foot"><span class="table-count" id="youtube-status" role="status">Enter a keyword to find videos.</span></div>
        </div>
      </section>

      <!-- QUICK LINKS VIEW -->
      <div class="view preset-view hidden" id="view-quicklinks">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">Quick Links</h1>
            <p class="page-sub">Save sites you scan often. Select multiple links to run a batch scan.</p>
          </div>
          <span class="count-chip" id="quick-count-chip">—</span>
        </div>
        <div class="card scan-card">
          <form id="quick-form">
            <div class="form-row">
              <div class="form-field flex-1">
                <label class="form-label" for="quick-input">Domain or URL</label>
                <div class="input-wrap">
                  <svg class="input-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M11 2L4 11h5l-1 7 7-9h-5l1-7z"/></svg>
                  <input id="quick-input" type="text" class="text-input" placeholder="e.g. toppersexam.com/govt-jobs.php" autocomplete="off" inputmode="url" spellcheck="false" required>
                </div>
              </div>
              <div class="form-field align-bottom">
                <button class="btn-primary" id="quick-add-button" type="submit">
                  <span>Add quick link</span>
                </button>
              </div>
            </div>
          </form>
        </div>
        <section class="card p0 preset-library" aria-labelledby="saved-links-heading">
          <h2 id="saved-links-heading">Saved links</h2>
          <div class="quick-bulk-bar">
            <label class="quick-bulk-label"><input type="checkbox" id="quick-link-select-all" aria-label="Select all saved links"><span id="quick-link-selected-label" aria-live="polite">Select all</span></label>
            <button type="button" class="btn-primary btn-sm" id="quick-link-scan-btn" disabled>Use selected in Scanner</button>
          </div>
          <div id="quick-list"></div>
        </section>
      </div>

      <!-- QUICK KEYWORDS VIEW -->
      <div class="view preset-view hidden" id="view-quickkeywords">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">Quick Keywords</h1>
            <p class="page-sub">Save keywords and tick any number of them to filter scans from the Scanner.</p>
          </div>
          <span class="count-chip" id="quick-keyword-count-chip">—</span>
        </div>
        <div class="card scan-card">
          <form id="quick-keyword-form">
            <div class="form-row">
              <div class="form-field flex-1">
                <label class="form-label" for="quick-keyword-input">Keyword <span class="form-label-hint">(add several at once with commas)</span></label>
                <div class="input-wrap">
                  <svg class="input-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3h6l8 8-6 6-8-8V3z"/><circle cx="6.5" cy="6.5" r="1"/></svg>
                  <input id="quick-keyword-input" type="text" class="text-input" placeholder="e.g. admit card, answer key, syllabus" autocomplete="off" maxlength="500" required>
                </div>
              </div>
              <div class="form-field align-bottom">
                <button class="btn-primary" id="quick-keyword-add-button" type="submit">
                  <span>Add keyword</span>
                </button>
              </div>
            </div>
          </form>
        </div>
        <section class="card p0 preset-library" aria-labelledby="saved-keywords-heading">
          <h2 id="saved-keywords-heading">Saved keywords</h2>
          <div class="quick-bulk-bar">
            <label class="quick-bulk-label"><input type="checkbox" id="quick-keyword-select-all" aria-label="Select all saved keywords"><span id="quick-keyword-selected-label" aria-live="polite">Select all</span></label>
            <button type="button" class="btn-primary btn-sm" id="quick-keyword-scan-btn" disabled>Use selected in Scanner</button>
          </div>
          <div id="quick-keyword-list"></div>
        </section>
      </div>

      <!-- SITES VIEW -->
      <div class="view hidden" id="view-sites">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">History</h1>
            <p class="page-sub">Find the latest saved scan for each website.</p>
          </div>
          <div class="results-actions">
            <span class="count-chip" id="site-count-chip">0 sites</span>
            <button class="btn-danger" id="clear-history-button" disabled>
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="M2 4h12M5.5 4V3a1 1 0 011-1h3a1 1 0 011 1v1M6 7v5M10 7v5"/><path d="M3 4l.9 9a1 1 0 001 .9h6.2a1 1 0 001-.9L13 4"/></svg>
              Clear history
            </button>
          </div>
        </div>
        <section class="card p0 history-card" aria-label="Scan history">
          <div class="history-toolbar">
            <label class="search-box history-search">
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" aria-hidden="true"><circle cx="7" cy="7" r="4.5"/><path d="m10.5 10.5 2 2"/></svg>
              <span class="sr-only">Search history</span>
              <input id="history-search" type="search" placeholder="Search by website or URL…" autocomplete="off">
            </label>
            <span class="history-page-size">10 sites per page</span>
          </div>
          <div class="history-table-wrap" role="region" aria-label="Scan history table" tabindex="0">
            <table class="history-table">
              <thead>
                <tr>
                  <th scope="col">Website</th>
                  <th scope="col">Last scanned</th>
                  <th scope="col">Status</th>
                  <th scope="col" class="history-pages">Pages</th>
                  <th scope="col"><span class="sr-only">Actions</span></th>
                </tr>
              </thead>
              <tbody id="sites-full-list">
                <tr><td class="history-empty" colspan="5">Loading history…</td></tr>
              </tbody>
            </table>
          </div>
          <footer class="table-foot history-footer">
            <span class="table-count" id="history-count" role="status"></span>
            <nav class="pagination" id="history-pagination" aria-label="History pagination"></nav>
          </footer>
        </section>
      </div>

      <!-- RESULTS VIEW -->
      <div class="view hidden" id="view-results">
        <div class="page-title-row results-header">
          <div>
            <h1 class="page-heading" id="results-heading">Recent Pages</h1>
            <p class="page-sub" id="results-subtitle">Open a site from History or run a new scan.</p>
          </div>
          <div class="results-actions results-toolbar">
            <div class="search-box">
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><circle cx="7" cy="7" r="4.5"/><path d="M12.5 12.5l-2-2"/></svg>
              <input id="table-search-input" type="search" aria-label="Filter results" placeholder="Filter results…">
            </div>
            <button class="btn-ghost" id="export-button" disabled>
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="M8 2v8M5 7l3 3 3-3"/><path d="M2 12v1a1 1 0 001 1h10a1 1 0 001-1v-1"/></svg>
              Export .xlsx
            </button>
            <button class="btn-ghost" id="export-txt-button" disabled>
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="M8 2v8M5 7l3 3 3-3"/><path d="M2 12v1a1 1 0 001 1h10a1 1 0 001-1v-1"/></svg>
              Export .txt
            </button>
            <button class="btn-danger" id="delete-button" disabled>
              <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="M2 4h12M5.5 4V3a1 1 0 011-1h3a1 1 0 011 1v1M6 7v5M10 7v5"/><path d="M3 4l.9 9a1 1 0 001 .9h6.2a1 1 0 001-.9L13 4"/></svg>
              Delete
            </button>
          </div>
        </div>

        <div id="scan-progress" class="loading-banner hidden" role="status">
          <span class="spinner"></span>
          <div class="scan-progress-body">
            <strong id="progress-title">Discovering pages…</strong>
            <p id="progress-copy"></p>
            <div class="progress-bar" id="progress-bar"><span></span></div>
          </div>
          <button type="button" class="btn-danger" id="stop-button">
            <svg viewBox="0 0 16 16" fill="currentColor"><rect x="3.5" y="3.5" width="9" height="9" rx="1.5"/></svg>
            Stop scan
          </button>
        </div>

        <div class="card p0 table-card">
          <div class="table-wrap" tabindex="0" role="region" aria-label="Scan results">
            <table class="result-table" role="table">
              <thead>
                <tr role="row">
                  <th scope="col" class="col-idx">#</th>
                  <th scope="col">Page Title</th>
                  <th scope="col">URL</th>
                  <th scope="col" class="col-idea">Idea</th>
                  <th scope="col" class="col-date">Last Modified</th>
                  <th scope="col" class="col-blog">Blog</th>
                </tr>
              </thead>
              <tbody id="results-body" role="rowgroup">
                <tr role="row"><td role="cell" colspan="6"><div class="table-empty">No results — run a scan or select a saved site.</div></td></tr>
              </tbody>
            </table>
          </div>
          <div class="table-foot">
            <span id="table-count" class="table-count" role="status">—</span>
            <nav class="pagination" id="pagination" aria-label="Pagination"></nav>
          </div>
        </div>
      </div>

      <div class="view hidden" id="view-createblog">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">Create Blog</h1>
            <p class="page-sub">Generate a draft from a topic without running a website scan.</p>
          </div>
        </div>
        <form id="direct-blog-form" class="card p0 direct-blog-form blog-form-options">
          <section class="direct-blog-panel direct-blog-brief" aria-labelledby="direct-brief-heading">
            <h2 class="direct-panel-heading" id="direct-brief-heading">Blog brief</h2>
            <fieldset>
              <legend>Website</legend>
              <div class="direct-brand-choices">
                <?php foreach (BLOG_BRANDS as $key => $brand): ?>
                  <label class="direct-brand-choice">
                    <input type="radio" name="brand" value="<?= $key ?>" data-domain="<?= $brand['name'] ?>.com" <?= $key === 'toppersexam' ? 'checked' : '' ?>>
                    <span class="direct-brand-icon" aria-hidden="true"><?= $brand['mark'] ?></span>
                    <span class="direct-brand-details"><strong><?= $brand['name'] ?></strong><small><?= $brand['category'] ?></small></span>
                  </label>
                <?php endforeach; ?>
              </div>
            </fieldset>
            <div class="form-field" id="direct-blog-type-field">
              <span class="form-label" id="direct-blog-type-label">Blog types</span>
              <details class="direct-blog-type-menu" data-direct-blog-type-menu>
                <summary aria-labelledby="direct-blog-type-label" data-direct-blog-type-summary>Auto — detect from topic</summary>
                <fieldset aria-label="Select one or more blog types">
                  <?php foreach (BLOG_TYPES as $value => $label): ?>
                    <label><input type="checkbox" name="types[]" value="<?= $value ?>" <?= $value === 'auto' ? 'checked' : '' ?>><span><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></span></label>
                  <?php endforeach; ?>
                </fieldset>
              </details>
            </div>
            <div class="form-field">
              <label class="form-label" for="direct-blog-topics">Blog topics</label>
              <textarea id="direct-blog-topics" class="direct-blog-topics" name="topics" rows="6" required aria-describedby="direct-topic-hint" placeholder="e.g. BPSC AEDO mock test preparation"></textarea>
              <p class="blog-options-hint" id="direct-topic-hint">Enter one topic per line. Each topic becomes a separate draft.</p>
            </div>
            <section class="direct-blog-remarks" aria-labelledby="direct-blog-remarks-heading">
              <div class="direct-blog-remarks-heading">
                <h3 id="direct-blog-remarks-heading">Writing remarks</h3>
                <span>Optional</span>
              </div>
              <div class="form-field">
                <label class="form-label" for="direct-blog-remark-preset">Saved remarks</label>
                <div class="direct-blog-remark-picker">
                  <select class="select-input" id="direct-blog-remark-preset">
                    <option value="">Choose a saved remark</option>
                    <option value="__new__">+ Add a new remark</option>
                  </select>
                </div>
              </div>
              <div class="form-field">
                <label class="form-label" for="direct-blog-remark">What should the blog include?</label>
                <textarea id="direct-blog-remark" class="direct-blog-topics direct-blog-remark" rows="4" maxlength="2000" aria-describedby="direct-blog-remark-hint" placeholder="e.g. Include a comparison table and three preparation tips."></textarea>
                <p class="blog-options-hint" id="direct-blog-remark-hint">Applies to every topic in this batch.</p>
              </div>
              <div class="direct-blog-remark-actions">
                <p class="blog-options-hint" id="direct-blog-remark-status" role="status"></p>
                <button type="button" class="btn-ghost" id="direct-blog-remark-save" disabled>Save remark</button>
              </div>
            </section>
          </section>
          <section class="direct-blog-panel direct-writing-panel" aria-labelledby="direct-writing-heading">
            <h2 class="direct-panel-heading" id="direct-writing-heading">Writing options</h2>
            <?php require __DIR__ . '/blog_options_fields.php'; ?>
          </section>
          <div class="direct-blog-footer">
            <button type="submit" class="btn-primary blog-options-submit" id="direct-blog-submit">Generate Blog</button>
            <p id="direct-blog-status" class="page-sub" role="status"></p>
          </div>
        </form>
        <ul id="direct-blog-jobs" class="direct-blog-jobs" aria-label="Drafts generated from topics"></ul>
      </div>

      <div class="view hidden" id="view-blogs">
        <div id="blog-library">
          <div class="page-title-row">
            <div>
              <h1 class="page-heading">Saved Blogs</h1>
            </div>
          </div>
          <div class="card p0 table-card">
            <div class="table-wrap" tabindex="0" role="region" aria-label="Saved blog drafts">
              <table>
                <thead><tr><th>Title</th><th>Source / Website</th><th>Saved</th><th>Actions</th></tr></thead>
                <tbody id="blog-list"></tbody>
              </table>
            </div>
          </div>
        </div>
        <div id="blog-preview" class="hidden">
          <div class="blog-preview-actions">
            <button type="button" class="btn-ghost" id="blog-back">← Saved Blogs</button>
            <div class="blog-draft-actions hidden" id="blog-draft-actions">
              <div class="blog-downloads" role="group" aria-label="Download blog">
                <a class="btn-ghost" id="blog-download-html" download>Download HTML</a>
                <a class="btn-ghost" id="blog-download-txt" download>Download TXT</a>
                <a class="btn-ghost" id="blog-download-csv" download>Download CSV</a>
              </div>
              <button type="button" class="btn-primary" id="blog-regenerate">
                <svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M16.5 9A6.5 6.5 0 1 0 14 15M16.5 4.5V9H12"/>
                </svg>
                <span>Regenerate with AI</span>
              </button>
            </div>
          </div>
          <p id="blog-status" class="page-sub" role="status"></p>
          <article class="card blog-article hidden" id="blog-article">
            <header class="blog-brand">
              <a id="blog-brand-link" href="https://toppersexam.com/" target="_blank" rel="noopener noreferrer">Toppersexam.com</a>
              <span>Blog draft</span>
            </header>
            <div class="blog-copy">
              <h1 id="blog-title" tabindex="-1"></h1>
              <div id="blog-content"></div>
              <p class="blog-source">Source <a class="cell-url" id="blog-source" target="_blank" rel="noopener noreferrer"></a></p>
            </div>
          </article>
        </div>
      </div>

      <div class="view hidden" id="view-settings">
        <div class="page-title-row">
          <div>
            <h1 class="page-heading">Settings</h1>
            <p class="page-sub">Blog drafts use the signed-in ChatGPT CLI.</p>
          </div>
          <button type="button" class="btn-ghost" id="blog-check-cli">Check sign-in</button>
        </div>
        <div class="agent-connections">
          <section class="card agent-connection">
            <h2>ChatGPT CLI</h2>
            <p class="agent-connection-status" data-codex-status role="status">Checking CLI sign-in…</p>
          </section>
        </div>
      </div>

    </main>
  </div>
</div>

<dialog id="offline-alert" class="blog-options offline-alert" aria-labelledby="offline-title" aria-describedby="offline-message">
  <h2 id="offline-title">No internet connection</h2>
  <p id="offline-message">Waiting for your connection to come back…</p>
</dialog>

<dialog id="blog-options" class="blog-options" aria-labelledby="blog-options-title" aria-describedby="blog-options-source">
  <form id="blog-options-form" class="blog-form-options">
    <div class="blog-options-header">
      <div>
        <h2 id="blog-options-title">Generate Blog</h2>
        <p id="blog-options-source" class="page-sub"></p>
      </div>
      <button type="button" class="btn-ghost" id="blog-options-close" aria-label="Close blog options">×</button>
    </div>
    <div class="blog-options-body">
      <p id="recruitment-blog-profile" class="blog-options-hint hidden">Recruitment master prompt active.</p>
      <?php require __DIR__ . '/blog_options_fields.php'; ?>
    </div>
    <div class="blog-options-footer">
      <button type="submit" class="btn-primary blog-options-submit" id="blog-options-submit">Generate Blog</button>
    </div>
  </form>
</dialog>

<dialog id="blog-writing" class="blog-writing" aria-labelledby="blog-writing-title" aria-describedby="blog-writing-topic">
  <div class="blog-writing-motion" aria-hidden="true">
    <div class="blog-writing-paper">
      <span></span><span></span><span></span><span></span>
    </div>
  </div>
  <h2 id="blog-writing-title" tabindex="-1" autofocus>Writing your blog</h2>
  <p id="blog-writing-topic" class="blog-writing-topic"></p>
  <p id="blog-writing-progress" class="blog-writing-progress" role="status"></p>
  <button type="button" class="btn-primary" id="blog-writing-background">Send to background</button>
</dialog>

<details id="blog-queue-widget" class="blog-queue-widget" hidden>
  <summary>Blog queue <span class="blog-queue-count" id="blog-queue-count">0</span></summary>
  <div class="blog-queue-content" aria-live="polite">
    <p class="blog-queue-summary" id="blog-queue-summary"></p>
    <ol id="blog-queue-list"></ol>
  </div>
</details>

<dialog id="install-help" class="blog-options install-help" aria-labelledby="install-help-title" aria-describedby="install-help-copy">
  <form method="dialog">
    <img src="assets/blog-maker.svg" width="56" height="56" alt="">
    <h2 id="install-help-title">Install Blog Maker</h2>
    <p id="install-help-copy" class="page-sub"></p>
    <button type="submit" class="btn-primary">OK</button>
  </form>
</dialog>

<script src="assets/install.js?v=<?= filemtime(__DIR__ . '/assets/install.js') ?>" defer></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.min.js" defer></script>
<script src="assets/app.js?v=<?= filemtime(__DIR__ . '/assets/app.js') ?>" defer></script>
<script src="assets/activity.js?v=<?= filemtime(__DIR__ . '/assets/activity.js') ?>" defer></script>
</body>
</html>
