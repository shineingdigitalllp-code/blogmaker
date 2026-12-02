(() => {
  /* ── Helpers ─────────────────────────────────────────── */
  const $ = (s, ctx = document) => ctx.querySelector(s);
  const $$ = (s, ctx = document) => [...ctx.querySelectorAll(s)];

  const POLL_MS = 2000;
  const BATCH_POLL_MS = 2500;
  const SEARCH_DEBOUNCE_MS = 300;
  const MAX_SCAN_KEYWORDS = 20; // mirrors MAX_KEYWORDS in api.php
  const EMPTY_DATA = {
    scan: null,
    results: [],
    pagination: { page: 1, per_page: 100, total: 0, total_pages: 1 },
  };

  const state = {
    domain: null,
    scan: null,
    results: [],
    sites: [],
    quickLinks: [],
    quickKeywords: [],
    pagination: EMPTY_DATA.pagination,
    query: '',
    selectedQuickLinks: new Set(),
    batchIds: [],
    batchScans: [],
    batchActive: false,
  };
  let pollTimer = null;
  let batchPollTimer = null;
  let searchTimer = null;
  let requestSeq = 0;
  let blogRequestSeq = 0;
  let openBlogId = null;
  let openBlogOptions = null;
  let openBlogRecruitment = false;
  let checkingBlogCli = false;
  const generatingBlogs = new Set();
  const regeneratingBlogs = new Set();
  const blogJobContexts = new Map();
  let blogQueueTimer = null;
  let blogQueueRefreshing = false;
  let renderedBlogJobs = '';
  let completedBlogJobIds = null;
  let activeWritingJobId = null;

  /* ── DOM refs ─────────────────────────────────────────── */
  const scanForm       = $('#scan-form');
  const siteInput      = $('#site-input');
  const timelineSelect = $('#timeline');
  const dateFrom = $('#scan-date-from');
  const dateTo = $('#scan-date-to');

  function syncDateRange() {
    const custom = timelineSelect.value === 'custom';
    $('#scan-date-range').classList.toggle('hidden', !custom);
    dateFrom.disabled = dateTo.disabled = !custom;
    dateFrom.required = dateTo.required = custom;
    dateTo.min = dateFrom.value || '1000-01-01';
  }

  function scanTimeWindow() {
    return timelineSelect.value === 'custom'
      ? { hours: 0, date_from: dateFrom.value, date_to: dateTo.value }
      : { hours: Number(timelineSelect.value) };
  }

  timelineSelect.addEventListener('change', syncDateRange);
  dateFrom.addEventListener('input', syncDateRange);
  syncDateRange();
  const keywordInput   = $('#keyword-input');
  const scanButton     = $('#scan-button');
  const scannerClearSites = $('#scanner-clear-sites');
  const resultsBody    = $('#results-body');
  const tableSearch    = $('#table-search-input');
  const navBadge       = $('#nav-badge');
  const paginationEl   = $('#pagination');
  const progressEl     = $('#scan-progress');
  const progressBar    = $('#progress-bar');
  const exportButton   = $('#export-button');
  const exportTxtButton = $('#export-txt-button');
  const deleteButton   = $('#delete-button');
  const stopButton     = $('#stop-button');
  const clearHistoryButton = $('#clear-history-button');
  const historySearch = $('#history-search');
  const historyPagination = $('#history-pagination');
  const historyPageSize = 10;
  let historyPage = 1;
  const keywordTagsRow = $('#keyword-tags-row');
  const keywordTags    = $('#keyword-tags');
  const batchPanel     = $('#batch-progress-panel');
  const batchSitesEl   = $('#batch-progress-sites');
  const batchStopBtn   = $('#batch-stop-btn');
  const sidebarToggle = $('#sidebar-toggle');
  $('#page-refresh')?.addEventListener('click', () => window.location.reload());
  const mobileLayout = window.matchMedia('(max-width: 760px)');

  /* ── Navigation ───────────────────────────────────────── */
  const NAV_VIEWS = { scanner: 'view-scanner', sites: 'view-sites', results: 'view-results', blogs: 'view-blogs', createblog: 'view-createblog', quicklinks: 'view-quicklinks', quickkeywords: 'view-quickkeywords', youtube: 'view-youtube', settings: 'view-settings' };
  const BREADCRUMBS = { scanner: 'Scanner', sites: 'History', results: 'Results', blogs: 'Saved Blogs', createblog: 'Create Blog', quicklinks: 'Quick Links', quickkeywords: 'Quick Keywords', youtube: 'YouTube Search', settings: 'Settings' };
  const workspaceStorageKey = 'blogMaker.workspaceView';
  const initialWorkspace = readWorkspaceView();
  let activeView = 'scanner';
  let activeBlogId = null;
  let lastResults = initialWorkspace.results;

  function readWorkspaceView() {
    for (const storage of ['sessionStorage', 'localStorage']) {
      try {
        const saved = JSON.parse(window[storage].getItem(workspaceStorageKey) ?? window[storage].getItem('pagewatch.workspaceView'));
        if (saved && Object.hasOwn(NAV_VIEWS, saved.view)) return saved;
      } catch { /* Try the next browser store. */ }
    }
    return {};
  }

  function saveWorkspaceView() {
    for (const storage of ['sessionStorage', 'localStorage']) {
      try {
        window[storage].setItem(workspaceStorageKey, JSON.stringify({
          view: activeView,
          blogId: activeBlogId,
          results: lastResults,
        }));
      } catch { /* Navigation remains available when browser storage is blocked. */ }
    }
  }

  function switchView(viewKey, { blogId = null } = {}) {
    activeView = viewKey;
    activeBlogId = blogId;
    saveWorkspaceView();
    $$('.nav-item').forEach(button => {
      const active = button.dataset.view === viewKey;
      button.classList.toggle('active', active);
      if (active) button.setAttribute('aria-current', 'page');
      else button.removeAttribute('aria-current');
    });
    Object.entries(NAV_VIEWS).forEach(([k, id]) =>
      $('#' + id)?.classList.toggle('hidden', k !== viewKey)
    );
    const bc = $('#breadcrumb-current');
    if (bc) bc.textContent = BREADCRUMBS[viewKey] || viewKey;
    if (mobileLayout.matches) closeMobileSidebar();
    if (viewKey === 'settings') checkBlogCli();
    if (viewKey === 'scanner') window.dispatchEvent(new Event('blog-maker:activity'));
  }

  $$('.nav-item').forEach(btn => {
    btn.addEventListener('click', () => {
      switchView(btn.dataset.view);
      if (btn.dataset.view === 'blogs') loadBlogs();
    });
  });

  /* ── Sidebar Toggle ────────────────────────────────────── */
  function syncSidebar() {
    const expanded = mobileLayout.matches
      ? document.body.classList.contains('sidebar-open')
      : !document.body.classList.contains('sidebar-collapsed');
    sidebarToggle.setAttribute('aria-expanded', String(expanded));
  }

  function closeMobileSidebar() {
    if (!document.body.classList.contains('sidebar-open')) return;
    sidebarToggle.focus();
    document.body.classList.remove('sidebar-open');
    syncSidebar();
  }

  sidebarToggle.addEventListener('click', () => {
    if (mobileLayout.matches && document.body.classList.contains('sidebar-open')) {
      closeMobileSidebar();
      return;
    }
    document.body.classList.toggle(mobileLayout.matches ? 'sidebar-open' : 'sidebar-collapsed');
    syncSidebar();
    if (mobileLayout.matches) $('#workspace-sidebar .nav-item.active').focus();
  });
  $('#sidebar-backdrop').addEventListener('click', closeMobileSidebar);
  document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeMobileSidebar();
  });
  mobileLayout.addEventListener('change', () => {
    closeMobileSidebar();
    syncSidebar();
  });
  syncSidebar();

  /* ── Utilities ────────────────────────────────────────── */
  const popupClasses = {
    container: 'swal-mac-backdrop',
    popup: 'swal-mac',
    title: 'swal-mac-title',
    htmlContainer: 'swal-mac-text',
    actions: 'swal-mac-actions',
  };

  const alerts = window.Swal;
  const toast = alerts?.mixin({
    toast: true,
    position: 'top-end',
    showConfirmButton: false,
    timer: 4500,
    timerProgressBar: true,
    showCloseButton: true,
    customClass: { popup: 'swal-mac-toast', htmlContainer: 'swal-mac-toast-text' },
    didOpen: el => {
      el.addEventListener('mouseenter', Swal.stopTimer);
      el.addEventListener('mouseleave', Swal.resumeTimer);
    },
  });

  function toastNotice(msg, type = 'success') {
    if (toast) return toast.fire({ icon: type, text: msg });
    const notice = document.createElement('div');
    notice.className = 'workspace-fallback-notice';
    notice.setAttribute('role', type === 'error' ? 'alert' : 'status');
    notice.textContent = msg;
    document.body.append(notice);
    setTimeout(() => notice.remove(), 4500);
  }

  function showNotice(msg, type = 'success') {
    if (type !== 'error' || !alerts) return toastNotice(msg, type);
    return Swal.fire({
      icon: 'error',
      title: 'Something went wrong',
      text: msg,
      confirmButtonText: 'OK',
      showCloseButton: true,
      buttonsStyling: false,
      customClass: { ...popupClasses, confirmButton: 'btn-primary' },
    });
  }

  function hideNotice() {
    if (alerts?.isVisible() && alerts.getPopup()?.classList.contains('swal2-toast')) alerts.close();
  }

  async function confirmAction({ title, text, confirmText }) {
    if (!alerts) return window.confirm([title, text].filter(Boolean).join('\n\n'));
    const result = await Swal.fire({
      icon: 'warning',
      title,
      text,
      showCancelButton: true,
      confirmButtonText: confirmText,
      cancelButtonText: 'Cancel',
      reverseButtons: true,
      focusCancel: true,
      buttonsStyling: false,
      customClass: { ...popupClasses, confirmButton: 'btn-danger', cancelButton: 'btn-ghost' },
    });
    return result.isConfirmed;
  }

  async function fetchJSON(url, opts = {}) {
    const res = await fetch(url, opts);
    const data = await res.json().catch(() => ({}));
    if (!res.ok || data.error) throw new Error(data.error || `Request failed (${res.status})`);
    return data;
  }

  const postBlog = (action, data) => fetchJSON(`api.php?action=${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(data),
  });

  function blogButton(label, classes, click) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = classes;
    button.textContent = label;
    button.addEventListener('click', click);
    return button;
  }

  function blogListMessage(text) {
    const cell = document.createElement('td');
    cell.colSpan = 4;
    const message = document.createElement('div');
    message.className = 'table-empty';
    message.setAttribute('role', 'status');
    message.textContent = text;
    cell.append(message);
    const row = document.createElement('tr');
    row.append(cell);
    $('#blog-list').replaceChildren(row);
  }

  async function loadBlogs({ silent = false } = {}) {
    const seq = ++blogRequestSeq;
    if (!silent) {
      openBlogId = null;
      if (activeView === 'blogs') {
        activeBlogId = null;
        saveWorkspaceView();
      }
      $('#blog-preview').classList.add('hidden');
      $('#blog-library').classList.remove('hidden');
      blogListMessage('Loading saved blogs…');
    }
    try {
      const { blogs } = await fetchJSON('api.php?action=blogs', { cache: 'no-store' });
      if (seq !== blogRequestSeq) return;
      if (!blogs.length) {
        blogListMessage('No drafts yet. Start from Create Blog or a scan result.');
        return;
      }
      const rows = blogs.map(blog => {
        const row = document.createElement('tr');
        const title = document.createElement('td');
        title.className = 'cell-title';
        title.textContent = blog.title;
        const source = document.createElement('td');
        const link = document.createElement('a');
        link.className = 'cell-url';
        link.href = blog.source_url || blog.brand.url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = new URL(link.href).hostname;
        source.append(link);
        const date = document.createElement('td');
        date.className = 'cell-date';
        date.textContent = fmtDate(blog.created_at);
        const actions = document.createElement('td');
        actions.className = 'blog-actions';
        actions.append(
          blogButton('View', 'btn-primary btn-sm', () => openBlog(blog.id)),
          blogButton('Delete', 'btn-danger', () => deleteBlog(blog))
        );
        row.append(title, source, date, actions);
        return row;
      });
      $('#blog-list').replaceChildren(...rows);
    } catch (err) {
      if (seq === blogRequestSeq && !silent) blogListMessage(err.message);
    }
  }

  async function checkBlogCli() {
    if (checkingBlogCli) return;
    checkingBlogCli = true;
    const refresh = $('#blog-check-cli');
    const cliStatus = $('[data-codex-status]');
    refresh.disabled = true;
    try {
      const codex = await fetchJSON('api.php?action=blog_cli_status', { cache: 'no-store' });
      cliStatus.textContent = codex.ready ? 'Signed in and ready to generate blogs.'
        : codex.error || (codex.installed ? 'Sign in with codex login on the server.' : 'Install Codex CLI on the server.');
      cliStatus.closest('.agent-connection').dataset.ready = String(codex.ready);
    } catch (err) {
      cliStatus.textContent = err.message;
    } finally {
      checkingBlogCli = false;
      refresh.disabled = false;
    }
  }

  $('#blog-check-cli').addEventListener('click', checkBlogCli);

  async function deleteBlog(blog) {
    if (!await confirmAction({ title: 'Delete blog draft?', text: blog.title, confirmText: 'Delete' })) return;
    try {
      await postBlog('blog_delete', { id: blog.id });
      state.results = state.results.map(item => item.blog_id === blog.id ? { ...item, blog_id: null } : item);
      renderResults();
      await loadBlogs();
      toastNotice('Blog draft deleted.');
    } catch (err) {
      showNotice(err.message, 'error');
    }
  }

  function renderBlogTable(title, rows) {
    const section = document.createElement('section');
    if (title) {
      const heading = document.createElement('h2');
      heading.textContent = title;
      section.append(heading);
    }
    const wrap = document.createElement('div');
    wrap.className = 'blog-table-wrap';
    const table = document.createElement('table');
    const body = table.createTBody();
    for (const cells of rows) {
      const row = body.insertRow();
      for (const cell of cells) {
        const element = document.createElement(cell.header ? 'th' : 'td');
        element.textContent = cell.text;
        element.colSpan = cell.colspan || 1;
        element.rowSpan = cell.rowspan || 1;
        row.append(element);
      }
    }
    wrap.append(table);
    section.append(wrap);
    return section;
  }

  function appendBlogParagraphs(parent, paragraphs) {
    for (const text of paragraphs) {
      const paragraph = document.createElement('p');
      for (const part of text.split(/(Toppersexam\.com)/gi)) {
        if (part.toLowerCase() === 'toppersexam.com') {
          const brand = document.createElement('strong');
          brand.textContent = 'Toppersexam.com';
          paragraph.append(brand);
        } else {
          paragraph.append(part);
        }
      }
      parent.append(paragraph);
    }
  }

  function appendBlogSeo(content, seo) {
    if (!seo || !Object.keys(seo).length) return;
    const labels = { meta_title: 'Meta Title', meta_description: 'Meta Description', keywords: 'Keywords', slug: 'SEO Slug' };
    const rows = Object.entries(labels).filter(([key]) => seo[key]).map(([key, label]) => [
      { text: label, header: true }, { text: Array.isArray(seo[key]) ? seo[key].join(', ') : seo[key] },
    ]);
    if (rows.length) content.append(renderBlogTable('SEO details', rows));
    if (seo.faq?.length) {
      const section = document.createElement('section');
      const heading = document.createElement('h2');
      heading.textContent = 'Frequently asked questions';
      section.append(heading);
      for (const { question, answer } of seo.faq) {
        const entry = document.createElement('details');
        const summary = document.createElement('summary');
        summary.textContent = question;
        entry.append(summary);
        appendBlogParagraphs(entry, [answer]);
        section.append(entry);
      }
      content.append(section);
    }
    if (seo.schema) {
      const details = document.createElement('details');
      const summary = document.createElement('summary');
      const code = document.createElement('pre');
      summary.textContent = 'Schema (JSON-LD)';
      code.textContent = JSON.stringify(seo.schema, null, 2);
      details.append(summary, code);
      content.append(details);
    }
  }

  function renderBlogContent(content, draft) {
    content.replaceChildren();
    const { intro, sections, tables } = draft;
    if (sections) {
      const lead = document.createElement('div');
      lead.className = 'blog-intro';
      appendBlogParagraphs(lead, intro);
      content.append(lead);
      for (const part of sections) {
        const section = document.createElement('section');
        const heading = document.createElement(part.level === 3 ? 'h3' : 'h2');
        heading.textContent = part.heading;
        section.append(heading);
        appendBlogParagraphs(section, part.paragraphs);
        if (part.list?.items.length) {
          const list = document.createElement(part.list.ordered ? 'ol' : 'ul');
          for (const text of part.list.items) {
            const item = document.createElement('li');
            item.textContent = text;
            list.append(item);
          }
          section.append(list);
        }
        for (const { label, url } of part.links ?? []) {
          const paragraph = document.createElement('p');
          const link = document.createElement('a');
          link.href = url;
          link.textContent = label;
          paragraph.append(link);
          section.append(paragraph);
        }
        for (const index of part.table_indexes) {
          const table = tables[index];
          section.append(renderBlogTable('', table.rows).firstElementChild);
        }
        content.append(section);
      }
      appendBlogSeo(content, draft.seo);
      return;
    }
    const { facts, topics } = draft;
    if (Object.keys(facts).length) {
      content.append(renderBlogTable('Key details', Object.entries(facts).map(([label, value]) => [
        { text: label, header: true }, { text: value },
      ])));
    }
    for (const table of tables) content.append(renderBlogTable(table.title, table.rows));
    if (topics.length) {
      content.append(renderBlogTable('Topics covered in the source', topics.map(topic => [{ text: topic }])));
    }
  }

  function syncBlogDraftActions() {
    const button = $('#blog-regenerate');
    $('#blog-draft-actions').classList.toggle('hidden', openBlogId === null);
    button.disabled = regeneratingBlogs.has(openBlogId);
    $('span', button).textContent = button.disabled ? 'Writing with AI…' : 'Regenerate with AI';
    if (openBlogId !== null) {
      for (const format of ['html', 'txt', 'csv']) {
        $(`#blog-download-${format}`).href = `api.php?action=blog_download&id=${encodeURIComponent(openBlogId)}&format=${format}`;
      }
    }
  }

  async function openBlog(id) {
    switchView('blogs', { blogId: id });
    const seq = ++blogRequestSeq;
    openBlogId = null;
    syncBlogDraftActions();
    $('#blog-library').classList.add('hidden');
    $('#blog-preview').classList.remove('hidden');
    const article = $('#blog-article');
    const status = $('#blog-status');
    article.classList.add('hidden');
    status.textContent = 'Loading blog draft…';
    try {
      const { blog } = await fetchJSON(`api.php?action=blog&id=${encodeURIComponent(id)}`);
      if (seq !== blogRequestSeq) return;
      const title = $('#blog-title');
      title.textContent = blog.title;
      const source = $('#blog-source');
      if (blog.source_url) source.href = blog.source_url;
      else source.removeAttribute('href');
      source.textContent = blog.source_url;
      source.parentElement.classList.toggle('hidden', !blog.source_url);
      const brand = $('#blog-brand-link');
      const suffix = document.createElement('span');
      suffix.textContent = '.com';
      brand.href = blog.brand.url;
      brand.replaceChildren(blog.brand.name, suffix);
      renderBlogContent($('#blog-content'), blog.content);
      openBlogId = id;
      openBlogOptions = blog.content.options;
      const brief = blog.content.direct;
      const types = brief?.types || (brief?.type ? [brief.type] : ['auto']);
      openBlogRecruitment = (brief?.brand || 'toppersexam') === 'toppersexam'
        && (blog.content.editorial_version === 9 || (types.some(type => type !== 'auto')
          ? types.includes('recruitment') : isRecruitmentTitle(brief?.topic || blog.title)));
      syncBlogDraftActions();
      status.textContent = regeneratingBlogs.has(id) ? 'Reading the source and writing a new draft…' : '';
      article.classList.remove('hidden');
      if (!$('#view-blogs').classList.contains('hidden')) title.focus();
    } catch (err) {
      if (seq === blogRequestSeq) status.textContent = err.message;
    }
  }

  const blogOptionsDialog = $('#blog-options');
  const blogWritingDialog = $('#blog-writing');
  const blogOptionsForm = $('#blog-options-form');
  const directBlogForm = $('#direct-blog-form');
  const blogQueueWidget = $('#blog-queue-widget');
  const blogQueueList = $('#blog-queue-list');
  let submitBlogOptions = null;
  const savedRemarkKey = 'blogMaker.blog-writing-remarks.v1';
  const defaultBlogOptions = { language: 'english', words: 1000 };

  function setWritingDraft(topic, progress) {
    $('#blog-writing-topic').textContent = topic;
    $('#blog-writing-progress').textContent = progress;
  }

  function renderBlogQueue(jobs, activeCount) {
    const count = Number(activeCount) || 0;
    $('#blog-queue-count').textContent = count;
    $('#blog-queue-summary').textContent = count
      ? `${count} task${count === 1 ? '' : 's'} active. Blogs are written one at a time.`
      : 'No active tasks. Recent results are shown below.';
    const ordered = [...jobs].sort((a, b) => Number(a.id) - Number(b.id));
    const running = ordered.filter(job => job.status === 'running');
    const queued = ordered.filter(job => job.status === 'queued');
    const recent = ordered.filter(job => job.status === 'completed' || job.status === 'failed').reverse();
    const completedIds = new Set(ordered.filter(job => job.status === 'completed').map(job => Number(job.id)));
    const hasNewDraft = [...completedIds].some(id => completedBlogJobIds
      ? !completedBlogJobIds.has(id)
      : blogJobContexts.has(id));
    completedBlogJobIds = completedIds;
    if (blogQueueWidget.hidden && jobs.length) blogQueueWidget.open = true;
    blogQueueWidget.hidden = jobs.length === 0;
    for (const job of ordered) {
      const id = Number(job.id);
      const context = blogJobContexts.get(id);
      if (!context || context.lastStatus === job.status) continue;
      context.lastStatus = job.status;
      context.onUpdate?.(job);
      if (job.status === 'completed' || job.status === 'failed') blogJobContexts.delete(id);
    }
    if (hasNewDraft && activeView === 'blogs' && !$('#blog-library').classList.contains('hidden')) {
      loadBlogs({ silent: true });
    }
    const visibleJobs = [...running, ...queued, ...recent];
    const signature = JSON.stringify(visibleJobs);
    if (signature !== renderedBlogJobs) {
      renderedBlogJobs = signature;
      renderBlogJobRows(visibleJobs);
    }

    if (blogWritingDialog.open) {
      const tracked = ordered.find(job => Number(job.id) === activeWritingJobId);
      if (tracked?.status === 'running') setWritingDraft(tracked.task_label, 'Writing in the background…');
      else if (tracked?.status === 'queued') setWritingDraft(tracked.task_label, 'Queued. The next draft starts when the current one is done.');
      else if (tracked?.status === 'completed') setWritingDraft(tracked.blog_title || tracked.task_label, 'Blog draft is ready.');
      else if (tracked?.status === 'failed') setWritingDraft(tracked.task_label, tracked.error_message || 'Could not generate this blog draft.');
      else setWritingDraft($('#blog-writing-topic').textContent, 'Draft is no longer in the queue.');
      $('#blog-writing-background').textContent = ['queued', 'running'].includes(tracked?.status) ? 'Send to background' : 'Close';
    }
  }

  function renderBlogJobRows(jobs) {
    let waitingPosition = 0;
    blogQueueList.replaceChildren(...jobs.map(job => {
      const row = document.createElement('li');
      row.className = 'blog-queue-item';
      const title = document.createElement('strong');
      title.textContent = job.task_label || 'Blog draft';
      title.title = title.textContent;
      const status = document.createElement('span');
      if (job.status === 'running') {
        status.textContent = 'Writing now…';
      } else if (job.status === 'queued') {
        waitingPosition++;
        status.textContent = `Waiting · position ${waitingPosition}`;
      } else if (job.status === 'failed') {
        row.classList.add('is-failed');
        status.textContent = job.error_message ? `Failed · ${job.error_message}` : 'Failed';
      } else {
        status.textContent = job.blog_title ? 'Draft ready' : 'Completed';
      }
      row.append(title, status);
      const actions = document.createElement('div');
      actions.className = 'blog-queue-actions';
      if (job.status === 'completed' && job.blog_title && job.blog_id) {
        actions.append(blogButton('Open draft', 'btn-ghost', () => openBlog(Number(job.blog_id))));
      }
      if (job.status !== 'running') {
        const remove = blogButton('Remove', 'btn-ghost', async () => {
          remove.disabled = true;
          try {
            const id = Number(job.id);
            await postBlog('blog_queue_remove', { id });
            const context = blogJobContexts.get(id);
            blogJobContexts.delete(id);
            context?.onUpdate?.({ ...job, status: 'removed' });
            row.remove();
            await refreshBlogQueue();
          } catch (err) {
            toastNotice(err.message, 'error');
            await refreshBlogQueue().catch(() => {});
          } finally {
            remove.disabled = false;
          }
        });
        remove.setAttribute('aria-label', `Remove ${title.textContent} from queue`);
        actions.append(remove);
      }
      if (actions.childElementCount) row.append(actions);
      return row;
    }));
  }

  async function refreshBlogQueue() {
    if (blogQueueRefreshing) return;
    clearTimeout(blogQueueTimer);
    blogQueueRefreshing = true;
    try {
      const data = await fetchJSON('api.php?action=blog_queue', { cache: 'no-store' });
      renderBlogQueue(data.jobs || [], data.active_count || 0);
    } finally {
      blogQueueRefreshing = false;
      if (!document.hidden) {
        const delay = Number($('#blog-queue-count').textContent) ? 2200 : 8000;
        blogQueueTimer = setTimeout(() => { refreshBlogQueue().catch(() => {}); }, delay);
      }
    }
  }

  async function queueBlogTask(type, payload, topic, onUpdate) {
    const result = await postBlog('blog_enqueue', { type, payload });
    const jobId = Number(result.job_id);
    blogJobContexts.set(jobId, { onUpdate, lastStatus: null });
    activeWritingJobId = jobId;
    blogQueueWidget.open = true;
    setWritingDraft(topic, result.queue_position > 1
      ? `Added to the queue at position ${result.queue_position}. You can keep working.`
      : 'Starting in the background. You can keep working.');
    $('#blog-writing-background').textContent = 'Send to background';
    if (!blogWritingDialog.open) blogWritingDialog.show();
    await refreshBlogQueue().catch(() => {});
    return result;
  }

  $('#blog-writing-background').addEventListener('click', () => {
    const pending = Number($('#blog-queue-count').textContent) > 0;
    blogWritingDialog.close();
    if (pending) toastNotice('Blog writing continues in the background.');
  });

  function readBlogOptions(data) {
    return { language: data.get('language'), words: Number(data.get('words')) };
  }

  function updateBlogOptions(form) {
    const { language, words } = readBlogOptions(new FormData(form));
    $('[data-blog-hinglish-help]', form).classList.toggle('hidden', language !== 'hinglish');
    $$('[data-blog-words]', form).forEach(button => {
      button.setAttribute('aria-pressed', String(Number(button.dataset.blogWords) === words));
    });
  }

  function isRecruitmentTitle(title) {
    return !/\b(?:admit card|hall ticket|answer key|merit list|cut[ -]?off|previous year papers?|results?|mock tests?|test series|mcqs|printed edition|study plan)\b/i.test(title)
      && /\b(?:recruitment|vacanc(?:y|ies)|hiring)\b|भर्ती|रिक्ति/iu.test(title);
  }

  function chooseBlogOptions(title, saved, submit, regenerating = false, recruitment = isRecruitmentTitle(title)) {
    const defaults = recruitment ? { language: 'hinglish', words: 1000 } : defaultBlogOptions;
    const options = saved?.language && saved.language !== 'source' ? saved : defaults;
    $('#recruitment-blog-profile').classList.toggle('hidden', !recruitment);
    for (const radio of $$('[name="language"]', blogOptionsForm)) radio.checked = radio.value === options.language;
    blogOptionsForm.elements.words.value = options.words ?? defaults.words;
    $('#blog-options-source').textContent = title || 'Source page';
    const action = regenerating ? 'Regenerate Blog' : 'Generate Blog';
    $('#blog-options-title').textContent = action;
    $('#blog-options-submit').textContent = action;
    submitBlogOptions = submit;
    updateBlogOptions(blogOptionsForm);
    blogOptionsDialog.showModal();
    $('.blog-options-body', blogOptionsForm).scrollTop = 0;
  }

  for (const form of [blogOptionsForm, directBlogForm]) {
    form.addEventListener('input', () => updateBlogOptions(form));
    for (const button of $$('[data-blog-words]', form)) {
      button.addEventListener('click', () => {
        form.elements.words.value = button.dataset.blogWords;
        updateBlogOptions(form);
      });
    }
  }
  blogOptionsForm.addEventListener('submit', event => {
    event.preventDefault();
    const form = new FormData(blogOptionsForm);
    const submit = submitBlogOptions;
    submitBlogOptions = null;
    blogOptionsDialog.close();
    submit?.(readBlogOptions(form));
  });
  $('#blog-options-close').addEventListener('click', () => {
    submitBlogOptions = null;
    blogOptionsDialog.close();
  });
  blogOptionsDialog.addEventListener('cancel', () => { submitBlogOptions = null; });
  const directTopics = $('#direct-blog-topics');
  const directStatus = $('#direct-blog-status');
  const directTypeMenu = $('[data-direct-blog-type-menu]', directBlogForm);
  const directTypeSummary = $('[data-direct-blog-type-summary]', directBlogForm);
  const directTypeChecks = $$('[name="types[]"]', directBlogForm);
  const directRemarkSelect = $('#direct-blog-remark-preset');
  const directRemark = $('#direct-blog-remark');
  const directRemarkSave = $('#direct-blog-remark-save');
  const directRemarkStatus = $('#direct-blog-remark-status');
  let loadedDirectRemark = null;
  let selectedExamTypes = ['auto'];
  const readDirectTopics = () => [...new Set(directTopics.value.split(/\r?\n/).map(topic => topic.trim()).filter(Boolean))];
  const readDirectTypes = () => directTypeChecks.filter(input => input.checked && !input.disabled).map(input => input.value);

  function savedDirectRemarks() {
    try {
      const saved = JSON.parse(localStorage.getItem(savedRemarkKey) ?? localStorage.getItem('pagewatch.blog-writing-remarks.v1') ?? '[]');
      return Array.isArray(saved) ? saved.filter(item => item && typeof item.id === 'string' && typeof item.text === 'string') : [];
    } catch { return []; }
  }

  function renderDirectRemarkChoices(selected = directRemarkSelect.value) {
    const saved = savedDirectRemarks();
    directRemarkSelect.replaceChildren(new Option('Choose a saved remark', ''), ...saved.map(item => new Option(item.text.slice(0, 90), item.id)), new Option('+ Add a new remark', '__new__'));
    directRemarkSelect.value = saved.some(item => item.id === selected) ? selected : (selected === '__new__' ? '__new__' : '');
  }

  function syncDirectRemarkSave() {
    const text = directRemark.value.trim();
    directRemarkSave.textContent = loadedDirectRemark ? 'Update saved remark' : 'Save remark';
    directRemarkSave.disabled = !text || text === loadedDirectRemark?.text;
  }

  renderDirectRemarkChoices();
  syncDirectRemarkSave();
  directRemarkSelect.addEventListener('change', () => {
    const selected = directRemarkSelect.value;
    loadedDirectRemark = savedDirectRemarks().find(item => item.id === selected) ?? null;
    directRemark.value = loadedDirectRemark?.text ?? '';
    directRemarkStatus.textContent = '';
    syncDirectRemarkSave();
    if (selected === '__new__') directRemark.focus();
  });
  directRemark.addEventListener('input', () => {
    directRemarkStatus.textContent = '';
    syncDirectRemarkSave();
  });

  directRemarkSave.addEventListener('click', () => {
    const text = directRemark.value.trim();
    if (!text || text === loadedDirectRemark?.text) return;
    const saved = savedDirectRemarks();
    const id = loadedDirectRemark?.id ?? `remark-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const existing = saved.findIndex(item => item.id === id);
    const item = { id, text };
    if (existing >= 0) saved[existing] = item; else saved.push(item);
    try {
      localStorage.setItem(savedRemarkKey, JSON.stringify(saved));
      renderDirectRemarkChoices(id);
      loadedDirectRemark = item;
      syncDirectRemarkSave();
      directRemarkStatus.textContent = 'Saved in this browser.';
    } catch {
      directRemarkStatus.textContent = 'Could not save this remark in this browser.';
    }
  });

  directTypeChecks.forEach(input => input.addEventListener('change', () => {
    if (input.value === 'auto' && input.checked) {
      directTypeChecks.filter(item => item !== input).forEach(item => { item.checked = false; });
    } else if (input.value !== 'auto' && input.checked) {
      const auto = directTypeChecks.find(item => item.value === 'auto');
      if (auto) auto.checked = false;
    } else if (!input.checked && !directTypeChecks.some(item => item !== input && item.checked)) {
      const auto = directTypeChecks.find(item => item.value === 'auto');
      if (auto) auto.checked = true;
    }
    selectedExamTypes = readDirectTypes();
    const chosen = directTypeChecks.filter(item => item.checked).map(item => item.labels[0]?.textContent.trim()).filter(Boolean);
    directTypeSummary.textContent = chosen.length === 1 ? chosen[0] : `${chosen.length} blog types selected`;
  }));

  function syncDirectBrand() {
    const brand = $('[name="brand"]:checked', directBlogForm);
    const isExamBrand = brand.value === 'toppersexam';
    $('#direct-blog-type-field').classList.toggle('hidden', !isExamBrand);
    directTypeChecks.forEach(input => { input.disabled = !isExamBrand; });
    if (!isExamBrand) {
      directTypeChecks.forEach(input => { input.checked = input.value === 'auto'; });
      directTypeSummary.textContent = directTypeChecks.find(input => input.value === 'auto')?.labels[0]?.textContent.trim() || 'Auto';
      directTypeMenu.open = false;
    } else {
      directTypeChecks.forEach(input => { input.checked = selectedExamTypes.includes(input.value); });
      const chosen = directTypeChecks.filter(item => item.checked).map(item => item.labels[0]?.textContent.trim()).filter(Boolean);
      directTypeSummary.textContent = chosen.length === 1 ? chosen[0] : `${chosen.length} blog types selected`;
    }
  }

  for (const radio of $$('[name="brand"]', directBlogForm)) radio.addEventListener('change', syncDirectBrand);
  syncDirectBrand();
  updateBlogOptions(directBlogForm);

  directBlogForm.addEventListener('submit', async event => {
    event.preventDefault();
    const submit = $('#direct-blog-submit');
    if (submit.disabled) return;
    const topics = readDirectTopics();
    if (!topics.length) {
      directStatus.textContent = 'Enter at least one blog topic.';
      return;
    }
    const form = new FormData(directBlogForm);
    const options = readBlogOptions(form);
    const brief = {
      brand: form.get('brand'),
      types: form.get('brand') === 'toppersexam' ? readDirectTypes() : ['auto'],
      remark: directRemark.value.trim(),
      options,
    };
    const jobs = $('#direct-blog-jobs');
    jobs.replaceChildren();
    submit.disabled = true;
    submit.textContent = 'Adding to queue…';
    let queued = 0;
    try {
      for (const topic of topics) {
        const row = document.createElement('li');
        const label = document.createElement('strong');
        const status = document.createElement('span');
        label.textContent = topic;
        status.textContent = 'Adding to queue…';
        row.append(label, status);
        jobs.append(row);
        try {
          let reportedStatus = false;
          const result = await queueBlogTask('create', { ...brief, topic }, topic, job => {
            reportedStatus = true;
            if (job.status === 'queued') status.textContent = 'Queued';
            if (job.status === 'running') status.textContent = 'Writing…';
            if (job.status === 'removed') status.textContent = 'Removed from queue';
            if (job.status === 'completed') {
              status.textContent = 'Saved';
              if (!row.querySelector('button')) {
                row.append(blogButton('View Draft', 'btn-ghost', () => openBlog(Number(job.blog_id))));
              }
            }
            if (job.status === 'failed') status.textContent = `Failed: ${job.error_message || 'Could not generate draft.'}`;
          });
          queued++;
          if (!reportedStatus) status.textContent = `Queued${result.queue_position > 1 ? ` · position ${result.queue_position}` : ''}`;
          directStatus.textContent = `${queued} of ${topics.length} draft tasks added to the queue.`;
        } catch (err) {
          status.textContent = `Could not queue: ${err.message}`;
        }
      }
      directStatus.textContent = queued
        ? `${queued} of ${topics.length} draft tasks queued. They will run one at a time; you can keep working.`
        : 'No draft tasks were added to the queue.';
      if (queued) toastNotice(`${queued} blog draft${queued === 1 ? '' : 's'} queued.`);
    } finally {
      submit.disabled = false;
      submit.textContent = 'Generate Blog';
    }
  });

  $('#blog-regenerate').addEventListener('click', () => {
    const id = openBlogId;
    if (id === null || regeneratingBlogs.has(id)) return;
    chooseBlogOptions($('#blog-title').textContent, openBlogOptions, options => regenerateBlog(id, options), true, openBlogRecruitment);
  });

  async function regenerateBlog(id, options) {
    regeneratingBlogs.add(id);
    syncBlogDraftActions();
    const status = $('#blog-status');
    status.textContent = 'Adding this draft to the blog queue…';
    try {
      const title = $('#blog-title').textContent;
      const result = await queueBlogTask('regenerate', { id, options }, title, job => {
        if (job.status === 'queued') status.textContent = 'Regeneration queued.';
        if (job.status === 'running') status.textContent = 'Writing a new version in the background…';
        if (job.status === 'removed') {
          regeneratingBlogs.delete(id);
          status.textContent = 'Removed from queue.';
        }
        if (job.status === 'completed') {
          regeneratingBlogs.delete(id);
          if (openBlogId === id && !$('#view-blogs').classList.contains('hidden')) openBlog(id).catch(() => {});
          toastNotice('AI-written blog saved.');
        }
        if (job.status === 'failed') {
          regeneratingBlogs.delete(id);
          status.textContent = job.error_message || 'Could not regenerate this blog.';
        }
        syncBlogDraftActions();
      });
      status.textContent = result.queue_position > 1
        ? `Regeneration queued at position ${result.queue_position}. You can keep working.`
        : 'Regeneration is starting in the background. You can keep working.';
    } catch (err) {
      regeneratingBlogs.delete(id);
      if (openBlogId === id) status.textContent = err.message;
      else showNotice(err.message, 'error');
    } finally {
      syncBlogDraftActions();
    }
  }

  async function generateBlog(item, options) {
    generatingBlogs.add(item.id);
    renderResults();
    try {
      const label = item.title || item.url;
      const result = await queueBlogTask('generate', { page_id: item.id, options }, label, job => {
        if (job.status === 'queued') return;
        if (job.status === 'running') return;
        generatingBlogs.delete(item.id);
        if (job.status === 'removed') {
          renderResults();
          return;
        }
        if (job.status === 'completed') {
          state.results = state.results.map(row => row.id === item.id ? { ...row, blog_id: Number(job.blog_id) } : row);
          toastNotice('Blog draft saved. Open it from the queue or Saved Blogs.');
        } else {
          toastNotice(job.error_message || 'Could not generate this blog draft.', 'error');
        }
        renderResults();
      });
      toastNotice(result.queue_position > 1
        ? `Blog added to the queue at position ${result.queue_position}.`
        : 'Blog draft is starting in the background.');
    } catch (err) {
      generatingBlogs.delete(item.id);
      showNotice(err.message, 'error');
      renderResults();
    }
  }

  $('#blog-back').addEventListener('click', loadBlogs);

  const youtubeForm = $('#youtube-search-form');
  const youtubeResults = $('#youtube-results');
  const youtubeStatus = $('#youtube-status');
  const youtubeSubmit = youtubeForm.querySelector('button[type="submit"]');
  const youtubeWindow = $('#youtube-window');
  const youtubeFrom = $('#youtube-from');
  const youtubeTo = $('#youtube-to');
  const youtubeFilter = $('#youtube-filter');
  const youtubeXlsx = $('#youtube-xlsx');
  const youtubeTxt = $('#youtube-txt');
  const youtubeClear = $('#youtube-clear');
  let youtubeVideos = [];
  let youtubeVisible = [];
  let youtubeExcluded = 0;
  let youtubeExporting = false;

  function syncYouTubeRange() {
    const custom = youtubeWindow.value === 'custom';
    $('#youtube-range').classList.toggle('hidden', !custom);
    youtubeFrom.disabled = youtubeTo.disabled = !custom;
    youtubeFrom.required = youtubeTo.required = custom;
    youtubeTo.min = youtubeFrom.value || '1000-01-01';
  }

  function renderYouTubeResults(message) {
    const filter = youtubeFilter.value.trim().toLowerCase();
    youtubeVisible = youtubeVideos.filter(video =>
      video.title.toLowerCase().includes(filter) || video.url.toLowerCase().includes(filter)
    );
    youtubeResults.replaceChildren();
    youtubeVisible.forEach((video, index) => {
      const row = youtubeResults.insertRow();
      const number = row.insertCell();
      number.className = 'col-idx';
      number.textContent = index + 1;
      const title = row.insertCell();
      title.className = 'cell-title';
      title.textContent = video.title || video.url;
      const link = document.createElement('a');
      link.className = 'cell-url';
      link.href = video.url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.textContent = video.url;
      row.insertCell().append(link);
      const date = row.insertCell();
      date.className = 'cell-date';
      date.textContent = video.published;
    });
    youtubeFilter.disabled = youtubeClear.disabled = youtubeVideos.length === 0;
    youtubeTxt.disabled = youtubeXlsx.disabled = youtubeVisible.length === 0 || youtubeExporting;
    const skipped = youtubeExcluded ? ` ${youtubeExcluded} videos lacked enough date detail for this window.` : '';
    youtubeStatus.textContent = message ?? `Showing ${youtubeVisible.length} of ${youtubeVideos.length} videos.${skipped}`;
  }

  youtubeWindow.addEventListener('change', syncYouTubeRange);
  youtubeFrom.addEventListener('input', syncYouTubeRange);
  syncYouTubeRange();
  youtubeFilter.addEventListener('input', () => renderYouTubeResults());
  youtubeClear.addEventListener('click', () => {
    youtubeVideos = [];
    youtubeExcluded = 0;
    youtubeFilter.value = '';
    renderYouTubeResults('Results cleared. Enter a keyword to search again.');
  });

  youtubeForm.addEventListener('submit', async event => {
    event.preventDefault();
    if (youtubeSubmit.disabled) return;
    const keyword = $('#youtube-keyword').value.trim();
    const windowValue = youtubeWindow.value;
    const timeWindow = windowValue === 'custom'
      ? { hours: 0, date_from: youtubeFrom.value, date_to: youtubeTo.value }
      : { hours: Number(windowValue) };
    youtubeSubmit.disabled = true;
    youtubeVideos = [];
    youtubeExcluded = 0;
    youtubeFilter.value = '';
    renderYouTubeResults('Searching YouTube and checking publish dates…');
    try {
      const data = await fetchJSON('api.php?action=youtube_search', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ keyword, ...timeWindow }),
      });
      youtubeExcluded = data.excluded_unknown;
      youtubeVideos = data.videos.map(video => ({
        ...video,
        published: video.published_at.length > 10
          ? new Date(video.published_at).toISOString().slice(0, 19).replace('T', ' ')
          : video.published_at || video.published_text || 'Unavailable',
      }));
      renderYouTubeResults();
    } catch (error) {
      renderYouTubeResults(error.message);
    } finally {
      youtubeSubmit.disabled = false;
    }
  });

  function downloadYouTube(blob, extension) {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `youtube-videos.${extension}`;
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  async function exportYouTube(format) {
    youtubeExporting = youtubeXlsx.disabled = youtubeTxt.disabled = true;
    try {
      const response = await fetch('api.php?action=youtube_export', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ videos: youtubeVisible, format }),
      });
      if (!response.ok) {
        const data = await response.json().catch(() => ({}));
        throw new Error(data.error || 'Export failed.');
      }
      downloadYouTube(await response.blob(), format);
    } catch (error) {
      youtubeStatus.textContent = error.message;
    } finally {
      youtubeExporting = false;
      youtubeXlsx.disabled = youtubeTxt.disabled = youtubeVisible.length === 0;
    }
  }
  youtubeTxt.addEventListener('click', () => exportYouTube('txt'));
  youtubeXlsx.addEventListener('click', () => exportYouTube('xlsx'));

  const fmtNumber = (v) => Number(v || 0).toLocaleString();

  function fmtDate(v) {
    if (!v) return '—';
    const d = new Date(v.replace(' ', 'T'));
    if (isNaN(d)) return v;
    return new Intl.DateTimeFormat(undefined, {
      day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit'
    }).format(d);
  }

  function relTime(v) {
    if (!v) return '';
    const d = new Date(v.replace(' ', 'T'));
    if (isNaN(d)) return '';
    const m = Math.floor((Date.now() - d) / 60000);
    if (m < 1) return 'just now';
    if (m < 60) return `${m}m ago`;
    const h = Math.floor(m / 60);
    if (h < 24) return `${h}h ago`;
    return `${Math.floor(h / 24)}d ago`;
  }

  function tlLabel(scan) {
    if (scan.date_from && scan.date_to) return `${scan.date_from} to ${scan.date_to} UTC`;
    const h = scan.timeline_hours;
    return { 0: 'All time', 24: 'Last 24h', 72: 'Last 3 days', 168: 'Last 7 days', 720: 'Last 30 days' }[+h] || `Last ${h}h`;
  }

  function firstLetter(domain) {
    return (domain || '?').replace(/^www\./, '').slice(0, 1).toUpperCase();
  }

  const isRunning = (scan) => scan?.status === 'running';

  function setSubmitting(on) {
    scanButton.disabled = on;
    updateScanButtonLabel(on);
  }

  // Ticked quick links turn the main button into a batch scan, so no separate button is needed.
  function updateScanButtonLabel(starting = scanButton.disabled) {
    const count = state.selectedQuickLinks.size;
    scanButton.querySelector('span').textContent = starting
      ? 'Starting…'
      : count ? `Scan ${count} site${count === 1 ? '' : 's'}` : 'Scan website';
    siteInput.disabled = count > 0;
    scannerClearSites.classList.toggle('hidden', !count);
    scannerClearSites.disabled = starting;
    $('#scanner-selection-status').textContent = count
      ? `${count} saved site${count === 1 ? '' : 's'} selected. Current filters apply to each site.`
      : '';
  }

  /* ── Keyword Tags ────────────────────────────────────── */
  function renderKeywordTags() {
    // The keyword input is the source of truth for which quick keywords are ticked.
    renderQuickKeywords();
    const raw = keywordInput.value;
    const terms = raw.split(',').map(t => t.trim()).filter(Boolean);
    if (!terms.length) {
      keywordTagsRow.classList.add('hidden');
      return;
    }
    keywordTagsRow.classList.remove('hidden');
    keywordTags.replaceChildren(
      ...terms.map(term => {
        const tag = document.createElement('span');
        tag.className = 'keyword-tag';
        tag.textContent = term;
        const removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'keyword-tag-remove';
        removeBtn.innerHTML = '&times;';
        removeBtn.addEventListener('click', () => {
          const newTerms = raw.split(',').map(t => t.trim()).filter(t => t && t !== term);
          keywordInput.value = newTerms.join(', ');
          renderKeywordTags();
        });
        tag.append(removeBtn);
        return tag;
      })
    );
  }

  keywordInput.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(renderKeywordTags, 200);
  });
  keywordInput.addEventListener('change', renderKeywordTags);

  /* ── Metrics ─────────────────────────────────────────── */
  function updateMetrics(scan) {
    $('#metric-results').textContent      = scan ? fmtNumber(scan.result_count) : '—';
    $('#metric-results-foot').textContent = scan ? `${scan.domain} · latest scan` : 'No scan selected';
    $('#metric-sitemaps').textContent     = scan?.sitemaps_checked != null ? fmtNumber(scan.sitemaps_checked) : '—';
    $('#metric-discovered').textContent   = scan?.urls_found != null ? fmtNumber(scan.urls_found) : '—';
    $('#metric-date').textContent         = scan ? fmtDate(scan.created_at) : '—';
    $('#metric-timeline').textContent     = scan ? tlLabel(scan) : 'Choose a saved site';
    const scanState = $('#scanner-scan-state');
    scanState.classList.toggle('hidden', !scan);
    if (scan) {
      scanState.dataset.status = scan.status;
      scanState.textContent = { running: 'Scanning', completed: 'Completed', stopped: 'Stopped', failed: 'Failed' }[scan.status] || scan.status;
    }
    $('#scanner-open-results').disabled = !scan;
  }

  $('#scanner-open-results').addEventListener('click', () => {
    if (state.scan?.domain) openSite(state.scan.domain);
  });

  /* ── Sidebar site list ───────────────────────────────── */
  function openSite(domain) {
    loadResults(domain);
    switchView('results');
  }

  function renderNavBadge() {
    navBadge.textContent = state.sites.length;
  }

  /* ── Scan history ───────────────────────────────────── */
  function renderSitesView() {
    const container = $('#sites-full-list');
    $('#site-count-chip').textContent = `${fmtNumber(state.sites.length)} site${state.sites.length !== 1 ? 's' : ''}`;
    clearHistoryButton.disabled = !state.sites.length;
    const query = historySearch.value.trim().toLowerCase();
    const matching = state.sites.filter(site =>
      [site.domain, site.site_url].some(value => value?.toLowerCase().includes(query)));
    const totalPages = Math.max(1, Math.ceil(matching.length / historyPageSize));
    historyPage = Math.min(historyPage, totalPages);
    const offset = (historyPage - 1) * historyPageSize;
    const visible = matching.slice(offset, offset + historyPageSize);

    if (visible.length) {
      container.replaceChildren(...visible.map(historyRow));
    } else {
      const row = document.createElement('tr');
      const cell = row.insertCell();
      cell.colSpan = 5;
      cell.className = 'history-empty';
      cell.textContent = state.sites.length
        ? 'No websites match this search.'
        : 'No saved scans yet. Start a scan from Scanner.';
      container.replaceChildren(row);
    }
    const first = fmtNumber(offset + 1);
    const range = visible.length > 1 ? `${first}–${fmtNumber(offset + visible.length)}` : first;
    $('#history-count').textContent = matching.length
      ? `Showing ${range} of ${fmtNumber(matching.length)} site${matching.length === 1 ? '' : 's'}`
      : 'Showing 0 sites';
    renderPageControls(historyPagination, historyPage, totalPages, matching.length > 0);
  }

  function historyRow(site) {
    const row = document.createElement('tr');
    row.classList.toggle('is-current', site.domain === state.domain);
    const name = document.createElement('th');
    name.scope = 'row';
    const siteLink = document.createElement('button');
    siteLink.type = 'button';
    siteLink.className = 'history-site';
    const letter = document.createElement('span');
    letter.className = 'history-site-letter';
    letter.setAttribute('aria-hidden', 'true');
    letter.textContent = firstLetter(site.domain);
    const domain = document.createElement('span');
    domain.textContent = site.domain;
    const path = (site.site_url ?? '').replace(/^https?:\/\//i, '').replace(/\/$/, '');
    if (path && path !== site.domain) {
      const url = document.createElement('small');
      url.textContent = path;
      domain.append(url);
    }
    siteLink.append(letter, domain);
    siteLink.addEventListener('click', () => openSite(site.domain));
    name.append(siteLink);
    row.append(name);

    const date = row.insertCell();
    date.textContent = fmtDate(site.created_at);
    const timeWindow = document.createElement('small');
    timeWindow.textContent = tlLabel(site);
    date.append(timeWindow);

    const status = document.createElement('span');
    status.className = 'history-status';
    status.dataset.status = site.status;
    status.textContent = ({
      completed: 'Completed', running: site.phase === null ? 'Queued' : 'Scanning',
      stopped: 'Stopped', failed: 'Failed',
    })[site.status] || 'Unknown';
    row.insertCell().append(status);

    const pages = row.insertCell();
    pages.className = 'history-pages';
    pages.textContent = fmtNumber(site.result_count);
    const action = blogButton('View results', 'btn-ghost history-view-button', () => openSite(site.domain));
    action.setAttribute('aria-label', `View results for ${site.domain}`);
    row.insertCell().append(action);
    return row;
  }

  historySearch.addEventListener('input', () => {
    historyPage = 1;
    renderSitesView();
  });
  historyPagination.addEventListener('click', event => {
    const button = event.target.closest('[data-page]');
    if (!button || button.disabled) return;
    historyPage = Number(button.dataset.page);
    renderSitesView();
    historyPagination.querySelector('[aria-current="page"]')?.focus();
  });

  /* ── Results table ───────────────────────────────────── */
  const ideaCache = new Map();
  const ideaQueue = new Map();
  const activeIdeas = new Set();
  const ideaObserver = new IntersectionObserver(entries => {
    for (const { target, isIntersecting } of entries) {
      const id = target.dataset.ideaPage;
      if (isIntersecting && target.isConnected && !ideaCache.has(id) && !activeIdeas.has(id)) {
        ideaQueue.set(id, target);
      } else if (ideaQueue.get(id) === target) {
        ideaQueue.delete(id);
      }
    }
    loadVisibleIdeas();
  }, { rootMargin: '80px 0px' });

  function showIdea(cell, idea) {
    cell.textContent = idea || '—';
    cell.classList.remove('is-pending');
  }

  function loadVisibleIdeas() {
    for (const [id, row] of ideaQueue) {
      if (activeIdeas.size >= 4) break;
      ideaQueue.delete(id);
      ideaObserver.unobserve(row);
      if (!row.isConnected || ideaCache.has(id) || activeIdeas.has(id)) continue;
      activeIdeas.add(id);
      $('.cell-idea', row).textContent = 'Loading…';
      fetchJSON(`api.php?action=page_idea&id=${encodeURIComponent(id)}`)
        .then(data => data.idea, () => null)
        .then(idea => {
          ideaCache.set(id, idea);
          const cell = $(`[data-idea-page="${CSS.escape(id)}"] .cell-idea`, resultsBody);
          if (cell) showIdea(cell, idea);
        })
        .finally(() => {
          activeIdeas.delete(id);
          loadVisibleIdeas();
        });
    }
  }

  function emptyMessage() {
    const { scan, query } = state;
    const terms = scan ? keywordTerms(scan) : '';
    if (isRunning(scan)) return terms
      ? `Scanning… pages matching "${terms}" will appear here as they are found.`
      : 'Discovering pages… results will appear here shortly.';
    if (scan?.status === 'failed') return scan.error_message || 'Scan failed.';
    if (query) return `No results match "${query}".`;
    if (terms) return `No pages matching "${terms}" were found${(scan.date_from || Number(scan.timeline_hours) > 0) ? ` in the ${tlLabel(scan).toLowerCase()}` : ''}.`;
    if (scan?.status === 'stopped') return 'Scan stopped before any pages were collected.';
    if (scan && (scan.date_from || Number(scan.timeline_hours) > 0)) return 'No pages with a modification or publication date in the selected time window were found.';
    return 'No results — run a scan or open a site from History.';
  }

  function buildRow(item, index, running) {
    const tr = document.createElement('tr');

    const tdIdx = document.createElement('td');
    tdIdx.className = 'col-idx';
    tdIdx.textContent = index;

    const tdTitle = document.createElement('td');
    const titleDiv = document.createElement('div');
    const pending = item.title === null && running;
    titleDiv.className = `cell-title${pending ? ' is-pending' : ''}`;
    titleDiv.textContent = item.title || (pending ? 'Fetching title…' : item.title === null ? 'Title not fetched' : 'Title unavailable');
    tdTitle.append(titleDiv);
    tdTitle.className = 'result-title';

    const tdUrl = document.createElement('td');
    const link = document.createElement('a');
    link.className = 'cell-url';
    link.href = item.url;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.textContent = item.url;
    link.title = item.url;
    tdUrl.append(link);
    tdUrl.className = 'result-source';

    const pageId = String(item.id);
    tr.dataset.ideaPage = pageId;
    const tdIdea = document.createElement('td');
    tdIdea.className = 'cell-idea';
    if (item.idea != null || ideaCache.has(pageId)) {
      showIdea(tdIdea, item.idea ?? ideaCache.get(pageId));
    } else {
      tdIdea.classList.add('is-pending');
      tdIdea.textContent = activeIdeas.has(pageId) ? 'Loading…' : '—';
      if (!activeIdeas.has(pageId)) ideaObserver.observe(tr);
    }

    const tdDate = document.createElement('td');
    tdDate.className = 'cell-date col-date';
    tdDate.textContent = item.lastmod ? fmtDate(item.lastmod) : '—';

    const tdBlog = document.createElement('td');
    tdBlog.className = 'col-blog';
    const generating = generatingBlogs.has(item.id);
    const button = blogButton(
      item.blog_id ? 'View Blog' : generating ? 'Generating…' : 'Generate Blog',
      'btn-primary btn-sm',
      () => item.blog_id
        ? openBlog(item.blog_id)
        : chooseBlogOptions(item.title || item.url, null, options => generateBlog(item, options))
    );
    button.disabled = generating && !item.blog_id;
    tdBlog.append(button);
    const cells = [tdIdx, tdTitle, tdUrl, tdIdea, tdDate, tdBlog];
    tr.setAttribute('role', 'row');
    for (const cell of cells) cell.setAttribute('role', 'cell');
    tr.append(...cells);
    return tr;
  }

  function appendEmptyRow(msg) {
    const tr = document.createElement('tr');
    const td = document.createElement('td');
    tr.setAttribute('role', 'row');
    td.setAttribute('role', 'cell');
    td.colSpan = 6;
    const div = document.createElement('div');
    div.className = 'table-empty';
    div.textContent = msg;
    td.append(div);
    tr.append(td);
    resultsBody.append(tr);
  }

  function renderResults() {
    ideaObserver.disconnect();
    ideaQueue.clear();
    resultsBody.replaceChildren();
    if (!state.results.length) {
      appendEmptyRow(emptyMessage());
    } else {
      const { page, per_page: perPage } = state.pagination;
      const offset = (page - 1) * perPage;
      const running = isRunning(state.scan);
      state.results.forEach((item, i) => resultsBody.append(buildRow(item, offset + i + 1, running)));
    }
    renderTableFooter();
    renderPagination();
  }

  function renderTableFooter() {
    const { page, per_page: perPage, total } = state.pagination;
    const from = (page - 1) * perPage + 1;
    $('#table-count').textContent = total
      ? `${fmtNumber(from)}–${fmtNumber(from + state.results.length - 1)} of ${fmtNumber(total)} pages`
      : '—';
  }

  /* ── Pagination ──────────────────────────────────────── */
  function pageItems(current, total) {
    const pages = [...new Set([1, total, current - 1, current, current + 1])]
      .filter(p => p >= 1 && p <= total)
      .sort((a, b) => a - b);
    return pages.flatMap((p, i) => (i && p - pages[i - 1] > 1 ? ['…', p] : [p]));
  }

  function pageButton(label, target, { active = false, disabled = false } = {}) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = `page-btn${active ? ' active' : ''}`;
    btn.textContent = label;
    btn.disabled = disabled;
    btn.dataset.page = target;
    if (active) btn.setAttribute('aria-current', 'page');
    return btn;
  }

  function renderPagination() {
    const { page, total_pages: totalPages } = state.pagination;
    renderPageControls(paginationEl, page, totalPages, false);
  }

  function renderPageControls(container, page, totalPages, showSingle) {
    if (totalPages <= 1 && !showSingle) {
      container.replaceChildren();
      return;
    }
    const controls = [pageButton('Prev', page - 1, { disabled: page === 1 })];
    pageItems(page, totalPages).forEach(item => {
      if (item === '…') {
        const gap = document.createElement('span');
        gap.className = 'page-gap';
        gap.textContent = '…';
        gap.setAttribute('aria-hidden', 'true');
        controls.push(gap);
      } else {
        controls.push(pageButton(item.toLocaleString(), item, { active: item === page }));
      }
    });
    controls.push(pageButton('Next', page + 1, { disabled: page === totalPages }));
    container.replaceChildren(...controls);
  }

  paginationEl.addEventListener('click', e => {
    const btn = e.target.closest('[data-page]');
    if (!btn || btn.disabled || !state.domain) return;
    loadResults(state.domain, { page: Number(btn.dataset.page) });
    $('.table-wrap').scrollTop = 0;
  });

  tableSearch.addEventListener('input', () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      state.query = tableSearch.value.trim();
      if (state.domain) loadResults(state.domain);
    }, SEARCH_DEBOUNCE_MS);
  });

  /* ── Scan progress ───────────────────────────────────── */
  function renderProgress() {
    const scan = state.scan;
    const running = isRunning(scan);
    progressEl.classList.toggle('hidden', !running);
    if (!running) return;

    const stopping = Number(scan.stop_requested) === 1;
    stopButton.disabled = stopping;
    const total = Number(scan.result_count || 0);
    $('#progress-title').textContent = stopping ? 'Stopping scan…' : 'Collecting pages…';
    $('#progress-copy').textContent = stopping
      ? `Finishing the current batch — the ${fmtNumber(total)} pages collected so far are saved with their titles.`
      : `${fmtNumber(total)} pages saved with titles · ${fmtNumber(scan.sitemaps_checked)} sitemaps checked.`;
    progressBar.classList.remove('is-determinate');
  }

  /* ── Apply a results payload to the UI ───────────────── */
  function keywordTerms(scan) {
    return (scan.keyword || '').split(',').filter(Boolean).join(', ');
  }

  function keywordNote(scan) {
    const terms = keywordTerms(scan);
    return terms ? ` · keyword: ${terms}` : '';
  }

  function subtitleFor(scan) {
    if (!scan) return 'Open a site from History or run a new scan.';
    const base = `${tlLabel(scan)} · scanned ${relTime(scan.created_at)}${keywordNote(scan)}`;
    if (scan.status === 'failed') return `${base} · failed: ${scan.error_message || 'unknown error'}`;
    return scan.status === 'stopped' ? `${base} · stopped early` : base;
  }

  function applyResults({ scan, results, pagination }, { silent = false } = {}) {
    state.scan = scan;
    state.results = results;
    state.pagination = pagination;
    state.domain = scan?.domain || null;
    lastResults = scan ? { domain: scan.domain, page: pagination.page, query: state.query } : null;
    saveWorkspaceView();

    $('#results-heading').textContent = state.domain || 'Recent Pages';
    $('#results-subtitle').textContent = subtitleFor(scan);
    exportButton.disabled = exportTxtButton.disabled = !scan || isRunning(scan);
    deleteButton.disabled = !state.domain;

    updateMetrics(scan);
    renderResults();
    renderProgress();
    if (!silent) {
      renderNavBadge();
      renderSitesView();
    }
  }

  /* ── Load results for a domain (also drives live polling) ── */
  async function loadResults(domain, { page = 1, silent = false, query } = {}) {
    const seq = ++requestSeq;
    clearTimeout(pollTimer);
    const domainChanged = domain !== state.domain;
    if (domainChanged || query !== undefined) {
      state.query = query ?? '';
      tableSearch.value = state.query;
    }
    if (!silent) hideNotice();

    try {
      const params = new URLSearchParams({ action: 'results', domain, page, q: state.query });
      const data = await fetchJSON(`api.php?${params}`);
      if (seq !== requestSeq) return;

      const wasRunning = !domainChanged && isRunning(state.scan);
      applyResults(data, { silent });
      if (data.scan && domainChanged) {
        siteInput.value = data.scan.site_url || domain;
        keywordInput.value = data.scan.keyword ? data.scan.keyword.split(',').join(', ') : '';
        timelineSelect.value = data.scan.date_from ? 'custom' : String(data.scan.timeline_hours ?? 0);
        dateFrom.value = data.scan.date_from || '';
        dateTo.value = data.scan.date_to || '';
        syncDateRange();
        renderKeywordTags();
      }
      if (wasRunning && !isRunning(data.scan)) await onScanFinished(data.scan);
    } catch (err) {
      if (seq === requestSeq) (silent ? toastNotice : showNotice)(err.message, 'error');
    }

    if (seq === requestSeq && isRunning(state.scan)) {
      pollTimer = setTimeout(
        () => loadResults(state.domain, { page: state.pagination.page, silent: true }),
        POLL_MS
      );
    }
  }

  async function refreshSites() {
    const data = await fetchJSON('api.php?action=sites');
    state.sites = data.sites || [];
    renderNavBadge();
    renderSitesView();
  }

  async function onScanFinished(scan) {
    await refreshSites().catch(() => {});
    const matching = scan.keyword ? ` matching "${keywordTerms(scan)}"` : '';
    if (scan.status === 'failed') {
      showNotice(scan.error_message || 'Scan failed.', 'error');
    } else if (scan.status === 'stopped') {
      showNotice(`Scan stopped. ${fmtNumber(scan.result_count)} pages${matching} were saved — you can export them now.`);
    } else {
      showNotice(`${fmtNumber(scan.result_count)} pages${matching} found for ${scan.domain}.`);
    }
  }

  /* ── Scan form (single site) ─────────────────────────── */
  scanForm.addEventListener('submit', async e => {
    e.preventDefault();

    // If sites are checked, do a batch scan instead
    if (state.selectedQuickLinks.size > 0) {
      return startBatchScan();
    }

    hideNotice();
    const site = siteInput.value.trim();
    if (!site) { showNotice('Enter a domain or URL, or select quick links to scan.', 'error'); return; }
    setSubmitting(true);
    try {
      const data = await fetchJSON('api.php?action=scan', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ site, ...scanTimeWindow(), keyword: keywordInput.value.trim() }),
      });
      state.domain = null;
      await refreshSites();
      await loadResults(data.domain);
      switchView('results');
    } catch (err) {
      showNotice(err.message || 'Scan failed to start. Check PHP and Python setup.', 'error');
    } finally {
      setSubmitting(false);
    }
  });

  /* ── Batch Scan (multi-site) ─────────────────────────── */
  async function startBatchScan() {
    hideNotice();
    const sites = [...state.selectedQuickLinks];
    if (!sites.length) return;

    setSubmitting(true);
    try {
      const data = await fetchJSON('api.php?action=batch_scan', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          sites,
          ...scanTimeWindow(),
          keyword: keywordInput.value.trim(),
        }),
      });

      if (data.failed?.length && !data.launched?.length) {
        showNotice(data.failed.map(f => `${f.site}: ${f.error}`).join('; '), 'error');
        return;
      }

      const ids = data.batch_id ? data.batch_id.split(',').map(Number) : [];
      state.batchIds = ids;
      state.batchActive = true;
      state.batchScans = [];

      // Clear selection
      state.selectedQuickLinks.clear();
      renderQuickLinks();
      updateBatchButton();

      if (data.skipped?.length) {
        toastNotice(`${data.skipped.length} site(s) already scanning — skipped.`, 'info');
      }
      if (data.failed?.length) {
        toastNotice(`${data.failed.length} site(s) failed to start.`, 'warning');
      }

      toastNotice(`Batch scan started for ${data.launched?.length || 0} site(s).`);

      await refreshSites();
      renderBatchPanel();
      startBatchPolling();

    } catch (err) {
      showNotice(err.message, 'error');
    } finally {
      setSubmitting(false);
    }
  }

  function renderBatchPanel() {
    if (!state.batchActive || !state.batchIds.length) {
      batchPanel.classList.add('hidden');
      return;
    }
    batchPanel.classList.remove('hidden');

    batchSitesEl.replaceChildren();
    const scans = state.batchScans;

    if (!scans.length) {
      const placeholder = document.createElement('div');
      placeholder.className = 'batch-site-row';
      placeholder.innerHTML = '<span class="batch-site-name">Waiting for scan data…</span>';
      batchSitesEl.append(placeholder);
      return;
    }

    let doneCount = 0;
    scans.forEach(scan => {
      const isDone = scan.status !== 'running';
      if (isDone) doneCount++;

      const row = document.createElement('div');
      row.className = `batch-site-row ${isDone ? 'is-done' : 'is-running'}`;

      const statusIcon = document.createElement('span');
      statusIcon.className = 'batch-site-status';
      if (scan.status === 'completed') {
        statusIcon.innerHTML = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M3.5 8.5l3 3 6-6"/></svg>';
        statusIcon.classList.add('status-done');
      } else if (scan.status === 'failed') {
        statusIcon.innerHTML = '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4l8 8M12 4l-8 8"/></svg>';
        statusIcon.classList.add('status-failed');
      } else if (scan.status === 'stopped') {
        statusIcon.innerHTML = '<svg viewBox="0 0 16 16" fill="currentColor"><rect x="4" y="4" width="8" height="8" rx="1"/></svg>';
        statusIcon.classList.add('status-stopped');
      } else {
        statusIcon.innerHTML = '<span class="spinner-sm"></span>';
      }

      const name = document.createElement('span');
      name.className = 'batch-site-name';
      name.textContent = scan.domain;

      const info = document.createElement('span');
      info.className = 'batch-site-info';
      if (scan.status === 'running') {
        const phase = scan.phase || 'queued';
        info.textContent = `${phase} · ${fmtNumber(scan.result_count || 0)} pages`;
      } else if (scan.status === 'completed') {
        info.textContent = `${fmtNumber(scan.result_count || 0)} pages`;
      } else if (scan.status === 'failed') {
        info.textContent = scan.error_message || 'Failed';
      } else {
        info.textContent = `Stopped · ${fmtNumber(scan.result_count || 0)} pages`;
      }

      const viewBtn = document.createElement('button');
      viewBtn.type = 'button';
      viewBtn.className = 'btn-ghost batch-view-btn';
      viewBtn.textContent = 'View';
      viewBtn.addEventListener('click', () => {
        openSite(scan.domain);
      });

      row.append(statusIcon, name, info, viewBtn);
      batchSitesEl.append(row);
    });

    // Update header
    const headerTitle = batchPanel.querySelector('.batch-progress-title strong');
    if (headerTitle) {
      const total = scans.length;
      if (doneCount === total) {
        headerTitle.textContent = `Batch Scan Complete — ${total} sites`;
        batchPanel.querySelector('.spinner')?.classList.add('hidden');
        batchStopBtn.classList.add('hidden');
      } else {
        headerTitle.textContent = `Batch Scan: ${doneCount}/${total} done`;
        batchPanel.querySelector('.spinner')?.classList.remove('hidden');
        batchStopBtn.classList.remove('hidden');
      }
    }
  }

  function startBatchPolling() {
    clearTimeout(batchPollTimer);
    pollBatchStatus();
  }

  async function pollBatchStatus() {
    if (!state.batchActive || !state.batchIds.length) return;

    try {
      const data = await fetchJSON(`api.php?action=batch_status&ids=${state.batchIds.join(',')}`);
      state.batchScans = data.scans || [];
      renderBatchPanel();

      // Refresh sites list to keep badges current
      await refreshSites().catch(() => {});

      // If the currently viewed domain is part of the batch and running, refresh results too
      if (state.domain) {
        const matchedScan = state.batchScans.find(s => s.domain === state.domain);
        if (matchedScan) {
          await loadResults(state.domain, { page: state.pagination.page, silent: true });
        }
      }

      if (data.all_done) {
        state.batchActive = false;
        renderBatchPanel();
        toastNotice('Batch scan complete!');
        return;
      }
    } catch {
      // Silently retry
    }

    if (state.batchActive) {
      batchPollTimer = setTimeout(pollBatchStatus, BATCH_POLL_MS);
    }
  }

  batchStopBtn.addEventListener('click', async () => {
    if (!state.batchIds.length) return;
    batchStopBtn.disabled = true;
    try {
      await fetchJSON('api.php?action=batch_stop', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ ids: state.batchIds.join(',') }),
      });
      toastNotice('Stopping all batch scans…');
    } catch (err) {
      showNotice(err.message, 'error');
    } finally {
      batchStopBtn.disabled = false;
    }
  });


  /* ── Stop (keeps everything collected so far) ────────── */
  stopButton.addEventListener('click', async () => {
    if (!state.domain) return;
    stopButton.disabled = true;
    try {
      await fetchJSON('api.php?action=stop', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ domain: state.domain }),
      });
      await loadResults(state.domain, { page: state.pagination.page, silent: true });
    } catch (err) {
      stopButton.disabled = false;
      showNotice(err.message, 'error');
    }
  });

  /* ── Export (always the complete result set) ─────────── */
  async function exportResults(button, format) {
    if (!state.domain) return;
    button.disabled = true;
    try {
      const params = new URLSearchParams({ action: 'export', domain: state.domain, format });
      const res = await fetch(`api.php?${params}`);
      if (!res.ok) throw new Error((await res.json().catch(() => ({}))).error || `Export failed (${res.status})`);
      const link = Object.assign(document.createElement('a'), {
        href: URL.createObjectURL(await res.blob()),
        download: `${state.domain}-pages.${format}`,
      });
      link.click();
      setTimeout(() => URL.revokeObjectURL(link.href), 1000);
      showNotice('Export ready — your download has started.');
    } catch (err) {
      showNotice(err.message, 'error');
    } finally {
      button.disabled = !state.scan || isRunning(state.scan);
    }
  }

  exportButton.addEventListener('click', () => exportResults(exportButton, 'xlsx'));
  exportTxtButton.addEventListener('click', () => exportResults(exportTxtButton, 'txt'));

  /* ── Delete ──────────────────────────────────────────── */
  async function reloadAfterRemoval() {
    state.domain = null;
    await refreshSites();
    if (state.sites.length) await loadResults(state.sites[0].domain);
    else applyResults(EMPTY_DATA);
  }

  clearHistoryButton.addEventListener('click', async () => {
    const confirmed = await confirmAction({
      title: 'Clear history?',
      text: 'All saved scans and results will be permanently deleted. Scans that are still running are kept. This cannot be undone.',
      confirmText: 'Clear history',
    });
    if (!confirmed) return;
    hideNotice();
    clearTimeout(pollTimer);
    requestSeq++;
    try {
      const data = await fetchJSON('api.php?action=clear_history', { method: 'POST' });
      await reloadAfterRemoval();
      showNotice(`History cleared — ${data.deleted_scans} scan(s) deleted.`);
    } catch (err) {
      showNotice(err.message, 'error');
    }
  });

  deleteButton.addEventListener('click', async () => {
    if (!state.domain) return;
    const domain = state.domain;
    const confirmed = await confirmAction({
      title: 'Delete saved scans?',
      text: `All saved scans and results for ${domain} will be permanently deleted. This cannot be undone.`,
      confirmText: 'Delete',
    });
    if (!confirmed) return;
    hideNotice();
    clearTimeout(pollTimer);
    requestSeq++;
    try {
      const data = await fetchJSON('api.php?action=delete', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ domain }),
      });
      await reloadAfterRemoval();
      showNotice(`Deleted ${data.deleted_scans} scan(s) for ${domain}.`);
    } catch (err) {
      showNotice(err.message, 'error');
    }
  });

  /* ── Quick Links (checkboxes + multi-select) ─────────── */
  const presetList     = $('#preset-list');
  const quickForm      = $('#quick-form');
  const quickInput     = $('#quick-input');
  const quickAddButton = $('#quick-add-button');
  const quickList      = $('#quick-list');
  const quickLinkAll   = $('#quick-link-select-all');
  const quickLinkScan  = $('#quick-link-scan-btn');

  function updatePresetSelection(checkbox, label, button, total, selected) {
    checkbox.disabled = total === 0;
    checkbox.checked = total > 0 && selected === total;
    checkbox.indeterminate = selected > 0 && selected < total;
    label.textContent = selected ? `${selected} of ${total} selected` : 'Select all';
    button.disabled = selected === 0;
  }

  quickLinkAll.addEventListener('change', () => {
    state.selectedQuickLinks = new Set(quickLinkAll.checked ? state.quickLinks.map(link => link.site) : []);
    updateBatchButton();
    renderQuickLinks();
  });
  quickLinkScan.addEventListener('click', () => {
    switchView('scanner');
    scanButton.focus();
  });

  function useQuickLink(site) {
    state.selectedQuickLinks.clear();
    updateBatchButton();
    renderQuickLinks();
    siteInput.value = site;
    switchView('scanner');
    siteInput.focus();
  }

  function toggleQuickLinkSelection(site) {
    if (state.selectedQuickLinks.has(site)) {
      state.selectedQuickLinks.delete(site);
    } else {
      state.selectedQuickLinks.add(site);
    }
    updateBatchButton();
    renderQuickLinks();
  }

  function updateBatchButton() {
    updateScanButtonLabel();
  }

  scannerClearSites.addEventListener('click', () => {
    state.selectedQuickLinks.clear();
    renderQuickLinks();
    updateBatchButton();
    siteInput.focus();
  });

  function buildQuickRow(link) {
    const row = document.createElement('div');
    row.className = 'quick-row';

    const checkWrap = document.createElement('label');
    checkWrap.className = 'quick-row-check';
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.checked = state.selectedQuickLinks.has(link.site);
    checkbox.setAttribute('aria-label', `Select ${link.site}`);
    checkbox.addEventListener('change', () => {
      const index = [...quickList.children].indexOf(row);
      toggleQuickLinkSelection(link.site);
      quickList.children[index]?.querySelector('input').focus();
    });
    checkWrap.append(checkbox);

    const site = document.createElement('span');
    site.className = 'quick-row-site';
    site.textContent = link.site;
    site.title = link.site;

    const actions = document.createElement('div');
    actions.className = 'quick-row-actions';
    const useBtn = document.createElement('button');
    useBtn.type = 'button';
    useBtn.className = 'btn-ghost';
    useBtn.textContent = 'Use link';
    useBtn.addEventListener('click', () => useQuickLink(link.site));
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn-danger';
    removeBtn.textContent = 'Remove';
    removeBtn.addEventListener('click', async () => {
      const confirmed = await confirmAction({
        title: 'Remove quick link?',
        text: `${link.site} will no longer appear in your Quick row.`,
        confirmText: 'Remove',
      });
      if (confirmed) {
        state.selectedQuickLinks.delete(link.site);
        updateBatchButton();
        mutateQuickLinks('quick_link_delete', { id: link.id }, 'Quick link removed.');
      }
    });
    actions.append(useBtn, removeBtn);
    row.append(checkWrap, site, actions);
    return row;
  }

  function emptyNote(className, text) {
    const el = document.createElement('div');
    el.className = className;
    el.textContent = text;
    return el;
  }

  function renderQuickLinks() {
    const { quickLinks } = state;
    updatePresetSelection(quickLinkAll, $('#quick-link-selected-label'), quickLinkScan, quickLinks.length,
      quickLinks.filter(link => state.selectedQuickLinks.has(link.site)).length);
    $('#quick-badge').textContent = quickLinks.length;
    $('#quick-count-chip').textContent = `${quickLinks.length} saved`;

    // Preset tags with checkboxes in the Scanner view
    presetList.replaceChildren(
      ...(quickLinks.length
        ? quickLinks.map(link => {
          const tag = document.createElement('label');
          tag.className = `preset-tag${state.selectedQuickLinks.has(link.site) ? ' is-selected' : ''}`;

          const checkbox = document.createElement('input');
          checkbox.type = 'checkbox';
          checkbox.className = 'preset-checkbox';
          checkbox.value = link.site;
          checkbox.checked = state.selectedQuickLinks.has(link.site);
          checkbox.addEventListener('change', (e) => {
            e.stopPropagation();
            const focused = document.activeElement === checkbox;
            toggleQuickLinkSelection(link.site);
            if (focused) $$('input', presetList).find(input => input.value === link.site)?.focus();
          });

          const label = document.createElement('span');
          label.textContent = link.site;

          tag.append(checkbox, label);
          return tag;
        })
        : [emptyNote('preset-empty', 'None yet \u2014 add some in Quick Links.')])
    );

    // Full list in Quick Links view
    quickList.replaceChildren(
      ...(quickLinks.length
        ? quickLinks.map(buildQuickRow)
        : [emptyNote('sites-empty-full', 'No quick links yet. Add your first one above.')])
    );
  }

  function applyQuickLinks(data) {
    state.quickLinks = data.quick_links;
    renderQuickLinks();
    updateBatchButton();
  }

  async function loadQuickLinks() {
    applyQuickLinks(await fetchJSON('api.php?action=quick_links', { cache: 'no-store' }));
  }

  async function mutateQuickLinks(action, payload, message) {
    hideNotice();
    try {
      applyQuickLinks(await fetchJSON(`api.php?action=${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      }));
      if (message) showNotice(message);
      return true;
    } catch (err) {
      showNotice(err.message, 'error');
      return false;
    }
  }

  quickForm.addEventListener('submit', async e => {
    e.preventDefault();
    const site = quickInput.value.trim();
    if (!site) return;
    quickAddButton.disabled = true;
    if (await mutateQuickLinks('quick_link_add', { site }, 'Quick link added.')) quickInput.value = '';
    renderQuickLinks();
    quickAddButton.disabled = false;
  });

  /* ── Quick Keywords (checkboxes + multi-select) ──────── */
  const keywordPresetList   = $('#keyword-preset-list');
  const quickKeywordForm    = $('#quick-keyword-form');
  const quickKeywordInput   = $('#quick-keyword-input');
  const quickKeywordAddBtn  = $('#quick-keyword-add-button');
  const quickKeywordList    = $('#quick-keyword-list');
  const quickKeywordAll     = $('#quick-keyword-select-all');
  const quickKeywordScanBtn = $('#quick-keyword-scan-btn');

  const keywordInputTerms = () => keywordInput.value.split(',').map(t => t.trim()).filter(Boolean);
  const keywordKey = (term) => term.toLowerCase().replace(/\s+/g, ' ');

  function selectedKeywordSet() {
    return new Set(keywordInputTerms().map(keywordKey));
  }

  function setKeywordTerms(terms) {
    keywordInput.value = terms.join(', ');
    renderKeywordTags();
  }

  // Adds or removes quick keywords in the Scanner's keyword field, keeping any hand-typed terms.
  function setQuickKeywordsSelected(keywords, selected) {
    const keys = new Set(keywords.map(keywordKey));
    let terms = keywordInputTerms().filter(t => !keys.has(keywordKey(t)));
    if (selected) {
      const room = MAX_SCAN_KEYWORDS - terms.length;
      if (keywords.length > room) {
        toastNotice(`A scan can use up to ${MAX_SCAN_KEYWORDS} keywords — only the first ${Math.max(room, 0)} were added.`, 'warning');
      }
      terms = [...terms, ...keywords.slice(0, Math.max(room, 0))];
    }
    setKeywordTerms(terms);
  }

  function toggleQuickKeyword(keyword) {
    setQuickKeywordsSelected([keyword], !selectedKeywordSet().has(keywordKey(keyword)));
  }

  function keywordPresetTag(text, isSelected, onToggle) {
    const tag = document.createElement('label');
    tag.className = `preset-tag is-keyword${isSelected ? ' is-selected' : ''}`;
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.className = 'preset-checkbox';
    checkbox.checked = isSelected;
    checkbox.addEventListener('change', onToggle);
    const label = document.createElement('span');
    label.textContent = text;
    tag.append(checkbox, label);
    return tag;
  }

  function buildQuickKeywordRow(item, selected) {
    const row = document.createElement('div');
    row.className = 'quick-row';

    const checkWrap = document.createElement('label');
    checkWrap.className = 'quick-row-check';
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.checked = selected.has(keywordKey(item.keyword));
    checkbox.setAttribute('aria-label', `Select ${item.keyword}`);
    checkbox.addEventListener('change', () => {
      const index = [...quickKeywordList.children].indexOf(row);
      toggleQuickKeyword(item.keyword);
      quickKeywordList.children[index]?.querySelector('input').focus();
    });
    checkWrap.append(checkbox);

    const name = document.createElement('span');
    name.className = 'quick-row-site';
    name.textContent = item.keyword;
    name.title = item.keyword;

    const actions = document.createElement('div');
    actions.className = 'quick-row-actions';
    const useBtn = document.createElement('button');
    useBtn.type = 'button';
    useBtn.className = 'btn-ghost';
    useBtn.textContent = 'Use keyword';
    useBtn.addEventListener('click', () => {
      setQuickKeywordsSelected([item.keyword], true);
      switchView('scanner');
      keywordInput.focus();
    });
    const removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'btn-danger';
    removeBtn.textContent = 'Remove';
    removeBtn.addEventListener('click', async () => {
      const confirmed = await confirmAction({
        title: 'Remove quick keyword?',
        text: `"${item.keyword}" will no longer appear in your Keywords row.`,
        confirmText: 'Remove',
      });
      if (!confirmed) return;
      if (selected.has(keywordKey(item.keyword))) setQuickKeywordsSelected([item.keyword], false);
      mutateQuickKeywords('quick_keyword_delete', { id: item.id }, 'Quick keyword removed.');
    });
    actions.append(useBtn, removeBtn);
    row.append(checkWrap, name, actions);
    return row;
  }

  function renderQuickKeywords() {
    const { quickKeywords } = state;
    const selected = selectedKeywordSet();
    const selectedCount = quickKeywords.filter(k => selected.has(keywordKey(k.keyword))).length;

    $('#quick-keyword-badge').textContent = quickKeywords.length;
    $('#quick-keyword-count-chip').textContent = `${quickKeywords.length} saved`;

    // Preset tags with checkboxes in the Scanner view
    keywordPresetList.replaceChildren(
      ...(quickKeywords.length
        ? quickKeywords.map(item =>
          keywordPresetTag(item.keyword, selected.has(keywordKey(item.keyword)), () => toggleQuickKeyword(item.keyword)))
        : [emptyNote('preset-empty', 'None yet — add some in Quick Keywords.')])
    );

    // Full list in Quick Keywords view
    quickKeywordList.replaceChildren(
      ...(quickKeywords.length
        ? quickKeywords.map(item => buildQuickKeywordRow(item, selected))
        : [emptyNote('sites-empty-full', 'No quick keywords yet. Add your first one above.')])
    );

    updatePresetSelection(quickKeywordAll, $('#quick-keyword-selected-label'), quickKeywordScanBtn,
      quickKeywords.length, selectedCount);
  }

  function applyQuickKeywords(data) {
    state.quickKeywords = data.quick_keywords;
    renderQuickKeywords();
  }

  async function mutateQuickKeywords(action, payload, message) {
    hideNotice();
    try {
      const data = await fetchJSON(`api.php?action=${action}`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      applyQuickKeywords(data);
      if (message) showNotice(data.skipped ? `${message} ${data.skipped} already saved, skipped.` : message);
      return true;
    } catch (err) {
      showNotice(err.message, 'error');
      return false;
    }
  }

  quickKeywordForm.addEventListener('submit', async e => {
    e.preventDefault();
    const keyword = quickKeywordInput.value.trim();
    if (!keyword) return;
    quickKeywordAddBtn.disabled = true;
    const many = keyword.includes(',');
    if (await mutateQuickKeywords('quick_keyword_add', { keyword }, many ? 'Quick keywords added.' : 'Quick keyword added.')) {
      quickKeywordInput.value = '';
    }
    quickKeywordAddBtn.disabled = false;
  });

  quickKeywordAll.addEventListener('change', () => {
    setQuickKeywordsSelected(state.quickKeywords.map(k => k.keyword), quickKeywordAll.checked);
  });

  quickKeywordScanBtn.addEventListener('click', () => {
    switchView('scanner');
    siteInput.focus();
  });

  /* ── Boot ────────────────────────────────────────────── */
  const offlineAlert = $('#offline-alert');
  function syncOfflineAlert() {
    if (!navigator.onLine && !offlineAlert.open) offlineAlert.showModal();
    if (navigator.onLine && offlineAlert.open) offlineAlert.close();
  }
  offlineAlert.addEventListener('cancel', event => event.preventDefault());
  window.addEventListener('offline', syncOfflineAlert);
  window.addEventListener('online', () => {
    syncOfflineAlert();
    refreshBlogQueue().catch(() => {});
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) clearTimeout(blogQueueTimer);
    else refreshBlogQueue().catch(() => {});
  });
  const startupView = Object.hasOwn(NAV_VIEWS, initialWorkspace.view) ? initialWorkspace.view : 'scanner';
  const startupBlogId = Number(initialWorkspace.blogId);
  if (startupView === 'blogs' && Number.isSafeInteger(startupBlogId) && startupBlogId > 0) {
    openBlog(startupBlogId);
  } else {
    switchView(startupView);
    if (startupView === 'blogs') loadBlogs();
  }

  refreshBlogQueue().catch(() => {});
  fetchJSON('api.php?action=quick_keywords', { cache: 'no-store' }).then(applyQuickKeywords)
    .catch(err => toastNotice(`Could not load quick keywords: ${err.message}`, 'error'));
  loadQuickLinks().catch(err => toastNotice(`Could not load quick links: ${err.message}`, 'error'));
  syncOfflineAlert();
  refreshSites()
    .then(() => {
      if (requestSeq > 0 || !state.sites.length) return;
      if (state.sites.some(site => site.domain === lastResults?.domain)) {
        const { domain, page, query } = lastResults;
        return loadResults(domain, {
          page: Number.isSafeInteger(page) && page > 0 ? page : 1,
          query: typeof query === 'string' ? query : '',
        });
      }
      return loadResults(state.sites[0].domain);
    })
    .catch(err => {
      appendEmptyRow('Could not connect to database. Check config.php and import schema.sql.');
      showNotice(err.message, 'error');
    });

})();
