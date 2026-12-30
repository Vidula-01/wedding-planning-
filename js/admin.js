/* ==========================================================
   WEDORA - Admin Panel Frontend Controller
   Full Add / Edit / Delete control across every website page.
   Communicates exclusively with php/admin_api.php
   ========================================================== */
(() => {
  'use strict';

  const API_URL   = 'php/admin_api.php';
  const LOGIN_URL = 'admin-login.html';

  const state = {
    section: 'overview',
    budgetSubTab: 'expenses',
    admin: null,
    vendorCategory: 'All',
    paymentStatus: 'All',
    usersMin: [],
    vendors: [],
    tasks: [],
    guests: [],
    budgetItems: [],
    payments: [],
    subscribers: [],
    siteFeatures: [],
    siteFaqs: [],
    pendingConfirm: null,
  };

  const sectionMeta = {
    overview:       { title: 'Platform Overview', sub: 'Monitor and manage every page of WEDORA in real time' },
    'site-content': { title: 'Home Page Content', sub: 'Add, edit or delete features, FAQs, announcement and contact details on index.html' },
    couples:        { title: 'Couples & Wedding Details', sub: 'Add new couples, edit wedding details, reset passwords or remove accounts' },
    vendors:        { title: 'Vendors Directory', sub: 'Add or remove platform-wide Wedora Picks or couple-saved vendors' },
    tasks:          { title: 'Couple Tasks', sub: 'Add, edit, update status or delete wedding planning tasks' },
    guests:         { title: 'Guests & RSVPs', sub: 'Add, edit or delete wedding guests and manage RSVP status' },
    budget:         { title: 'Budget & Payments', sub: 'Add, edit or delete budget expenses and scheduled wedding payments' },
    subscribers:    { title: 'Newsletter Subscribers', sub: 'Add, search, export or remove newsletter subscribers' },
    settings:       { title: 'Admin Settings', sub: 'Update your administrator profile, password and team access' },
  };

  /* -------------------- Helpers -------------------- */
  function esc(str) {
    const div = document.createElement('div');
    div.textContent = str ?? '';
    return div.innerHTML;
  }

  function money(n) {
    const num = Number(n || 0);
    return 'Rs. ' + num.toLocaleString('en-US', { maximumFractionDigits: 2 });
  }

  function fmtDate(val) {
    if (!val) return '—';
    const d = new Date(String(val).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return String(val);
    return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
  }

  let toastTimer = null;
  function showToast(msg, isError = false) {
    const el = document.getElementById('adminToast');
    if (!el) return;
    el.textContent = msg;
    el.className = 'toast is-visible' + (isError ? ' is-error' : '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.className = 'toast'; }, 3200);
  }

  function setAlert(id, msg, type = 'error') {
    const el = document.getElementById(id);
    if (!el) return;
    if (!msg) {
      el.className = 'modal-alert';
      el.textContent = '';
      return;
    }
    el.className = `modal-alert is-${type}`;
    el.textContent = msg;
  }

  function openModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.add('is-open');
    el.setAttribute('aria-hidden', 'false');
  }

  function closeModal(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.classList.remove('is-open');
    el.setAttribute('aria-hidden', 'true');
  }

  function populateUserSelect(selectId, selectedId = '', includeGlobal = false) {
    const sel = document.getElementById(selectId);
    if (!sel) return;
    const prefix = includeGlobal
      ? '<option value="">Platform / Global (shown to all couples)</option>'
      : '<option value="">-- Select Couple --</option>';
    sel.innerHTML = prefix + state.usersMin.map((u) =>
      `<option value="${u.id}">${esc(u.full_name)} (${esc(u.email)})</option>`
    ).join('');
    sel.value = selectedId ? String(selectedId) : '';
  }

  async function apiGet(action, params = {}) {
    const url = new URL(API_URL, window.location.href);
    url.searchParams.set('action', action);
    Object.entries(params).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') url.searchParams.set(k, v);
    });
    const res = await fetch(url.toString(), {
      method: 'GET',
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
    });
    if (res.status === 401) {
      window.location.href = LOGIN_URL;
      throw new Error('Unauthorized');
    }
    const data = await res.json();
    if (!res.ok || !data.success) throw new Error(data.message || 'Request failed');
    return data;
  }

  async function apiPost(action, payload = {}) {
    const url = new URL(API_URL, window.location.href);
    url.searchParams.set('action', action);
    const res = await fetch(url.toString(), {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      credentials: 'same-origin',
      body: JSON.stringify(payload),
    });
    if (res.status === 401) {
      window.location.href = LOGIN_URL;
      throw new Error('Unauthorized');
    }
    const data = await res.json();
    if (!res.ok || !data.success) throw new Error(data.message || 'Request failed');
    return data;
  }

  function confirmAction(title, message, okLabel, onConfirm) {
    document.getElementById('confirmTitle').textContent = title;
    document.getElementById('confirmMessage').textContent = message;
    document.getElementById('confirmOkBtn').textContent = okLabel || 'Delete';
    state.pendingConfirm = onConfirm;
    openModal('confirmModal');
  }

  /* -------------------- Navigation -------------------- */
  function switchSection(name) {
    if (!sectionMeta[name]) name = 'overview';
    state.section = name;

    document.querySelectorAll('.sidebar-nav .nav-item').forEach((a) => {
      a.classList.toggle('is-active', a.dataset.section === name);
    });
    document.querySelectorAll('.admin-section').forEach((sec) => {
      sec.classList.toggle('is-active', sec.id === `section-${name}`);
    });

    document.getElementById('topbarHeading').textContent = sectionMeta[name].title;
    document.getElementById('topbarSub').textContent = sectionMeta[name].sub;

    const sidebar = document.getElementById('sidebar');
    if (sidebar) sidebar.classList.remove('is-open');

    if (window.location.hash !== `#${name}`) {
      history.replaceState(null, '', `#${name}`);
    }

    loadSectionData(name);
  }

  function loadSectionData(name) {
    switch (name) {
      case 'overview':     return loadOverview();
      case 'site-content': return loadSiteContent();
      case 'couples':      return loadCouples();
      case 'vendors':      return loadVendors();
      case 'tasks':        return loadTasks();
      case 'guests':       return loadGuests();
      case 'budget':       return loadBudgetSection();
      case 'subscribers':  return loadSubscribers();
      case 'settings':     return loadAdmins();
    }
  }

  /* -------------------- 1. Overview -------------------- */
  async function loadOverview() {
    try {
      const data = await apiGet('overview');
      state.admin = data.admin;
      renderAdminHeader(data.admin);

      const s = data.stats;
      document.getElementById('todayDateText').textContent = new Date().toLocaleDateString('en-GB', {
        day: 'numeric', month: 'short', year: 'numeric'
      });
      document.getElementById('welcomeAdminName').textContent = `Welcome Back, ${data.admin.full_name}`;
      document.getElementById('bannerCouplesCount').textContent = s.total_couples;

      document.getElementById('statCouples').textContent = s.total_couples;
      document.getElementById('statCouplesSub').textContent = `${s.new_couples_30d} joined in last 30 days`;

      document.getElementById('statWeddings').textContent = s.upcoming_weddings;
      document.getElementById('statWeddingsSub').textContent = `${s.configured_weddings} total dates configured`;

      const bPct = s.planned_budget > 0 ? Math.min(100, Math.round((s.spent_budget / s.planned_budget) * 100)) : 0;
      document.getElementById('statBudget').textContent = money(s.planned_budget);
      document.getElementById('statBudgetBar').style.width = `${bPct}%`;
      document.getElementById('statBudgetSpent').textContent = `${money(s.spent_budget)} spent`;
      document.getElementById('statBudgetPct').textContent = `${bPct}%`;

      document.getElementById('statVendors').textContent = s.total_vendors;
      document.getElementById('statSubscribersSub').textContent = `${s.total_subscribers} newsletter subscribers`;

      const tTotal = s.tasks.total || 0;
      const tDone  = s.tasks.completed || 0;
      const tPct   = tTotal > 0 ? Math.round((tDone / tTotal) * 100) : 0;
      document.getElementById('ovTasksRatio').textContent = `${tDone} / ${tTotal}`;
      document.getElementById('ovTasksBar').style.width = `${tPct}%`;
      document.getElementById('ovTasksBreakdown').textContent = `${s.tasks.todo} To Do · ${s.tasks.in_progress} In Progress`;

      const gTotal = s.guests.total || 0;
      const gConf  = s.guests.confirmed || 0;
      const gPct   = gTotal > 0 ? Math.round((gConf / gTotal) * 100) : 0;
      document.getElementById('ovGuestsRatio').textContent = `${gConf} / ${gTotal}`;
      document.getElementById('ovGuestsBar').style.width = `${gPct}%`;
      document.getElementById('ovGuestsBreakdown').textContent = `${s.guests.pending} Pending · ${s.guests.not_attending} Not Attending`;

      document.getElementById('ovPayUpcoming').textContent = `Upcoming (${s.payments.upcoming_count}): ${money(s.payments.upcoming_amount)}`;
      document.getElementById('ovPayOverdue').textContent  = `Overdue (${s.payments.overdue_count}): ${money(s.payments.overdue_amount)}`;
      document.getElementById('ovPayPaid').textContent     = `Paid (${s.payments.paid_count}): ${money(s.payments.paid_amount)}`;

      const recentEl = document.getElementById('overviewRecentCouples');
      if (!data.recent_couples.length) {
        recentEl.innerHTML = '<p class="empty-note">No couples registered yet.</p>';
      } else {
        recentEl.innerHTML = data.recent_couples.map((c) => {
          const coupleTitle = (c.bride_name && c.groom_name) ? `${c.bride_name} & ${c.groom_name}` : c.full_name;
          return `
            <div class="mini-item">
              <div class="mini-item-main">
                <div class="mini-item-title">${esc(coupleTitle)}</div>
                <div class="mini-item-sub">${esc(c.email)} · ${esc(c.phone)}</div>
              </div>
              <span class="mini-item-badge">${fmtDate(c.created_at)}</span>
            </div>
          `;
        }).join('');
      }

      const wedEl = document.getElementById('overviewUpcomingWeddings');
      if (!data.upcoming_weddings.length) {
        wedEl.innerHTML = '<p class="empty-note">No upcoming wedding dates set yet.</p>';
      } else {
        wedEl.innerHTML = data.upcoming_weddings.map((w) => {
          const title = (w.bride_name && w.groom_name) ? `${w.bride_name} & ${w.groom_name}` : w.full_name;
          return `
            <div class="mini-item">
              <div class="mini-item-main">
                <div class="mini-item-title">${esc(title)}</div>
                <div class="mini-item-sub">${esc(w.wedding_venue || 'Venue TBA')} · ${fmtDate(w.wedding_date)}</div>
              </div>
              <span class="mini-item-badge">${Number(w.days_left)} days</span>
            </div>
          `;
        }).join('');
      }

      const catsEl = document.getElementById('overviewVendorCats');
      if (!data.vendor_categories.length) {
        catsEl.innerHTML = '<p class="empty-note">No vendor records yet.</p>';
      } else {
        const maxCount = Math.max(...data.vendor_categories.map((v) => Number(v.count || 0)), 1);
        catsEl.innerHTML = data.vendor_categories.map((vc) => {
          const pct = Math.round((Number(vc.count) / maxCount) * 100);
          return `
            <div class="cat-bar-row">
              <div class="cat-bar-head">
                <span>${esc(vc.category)}</span>
                <span>${Number(vc.count)} vendor${Number(vc.count) === 1 ? '' : 's'} (Avg ${money(vc.avg_price)})</span>
              </div>
              <div class="cat-bar-track"><div class="cat-bar-fill" style="width:${pct}%"></div></div>
            </div>
          `;
        }).join('');
      }

      document.getElementById('adminLoading').style.display = 'none';
      document.getElementById('adminApp').style.display = 'block';
    } catch (err) {
      if (err.message !== 'Unauthorized') {
        document.getElementById('adminLoading').textContent = err.message || 'Could not load admin dashboard.';
      }
    }
  }

  function renderAdminHeader(admin) {
    if (!admin) return;
    document.getElementById('adminAvatar').textContent = (admin.full_name || 'A').trim().charAt(0).toUpperCase();
    document.getElementById('adminChipName').textContent = admin.full_name;
    document.getElementById('adminChipEmail').textContent = admin.email;
    document.getElementById('adminChipRole').textContent = admin.role;
  }

  /* -------------------- 2. Home Page Content -------------------- */
  async function loadSiteContent() {
    try {
      const data = await apiGet('site_content');
      const s = data.settings || {};
      document.getElementById('siteAnnouncement').value   = s.announcement_text || '';
      document.getElementById('siteHeroSubtitle').value   = s.hero_subtitle || '';
      document.getElementById('siteContactEmail').value   = s.contact_email || '';
      document.getElementById('siteContactPhone').value   = s.contact_phone || '';
      document.getElementById('siteOfficeLocation').value = s.office_location || '';
      document.getElementById('siteOfficeHours').value    = s.office_hours || '';

      state.siteFeatures = data.features || [];
      state.siteFaqs     = data.faqs || [];

      const fEl = document.getElementById('siteFeaturesList');
      fEl.innerHTML = state.siteFeatures.length ? state.siteFeatures.map((f) => `
        <div class="mini-item">
          <div class="mini-item-main">
            <div class="mini-item-title">${esc(f.title)}</div>
            <div class="mini-item-sub">${esc(f.description)}</div>
          </div>
          <div class="row-actions">
            <button type="button" class="icon-btn" data-edit-site-item="${f.id}" data-type="feature">Edit</button>
            <button type="button" class="icon-btn is-danger" data-del-site-item="${f.id}" data-label="${esc(f.title)}">Delete</button>
          </div>
        </div>
      `).join('') : '<p class="empty-note">No feature cards. Click "+ Add Feature" to add one.</p>';

      const qEl = document.getElementById('siteFaqsList');
      qEl.innerHTML = state.siteFaqs.length ? state.siteFaqs.map((q) => `
        <div class="mini-item">
          <div class="mini-item-main">
            <div class="mini-item-title">${esc(q.title)}</div>
            <div class="mini-item-sub">${esc(q.description)}</div>
          </div>
          <div class="row-actions">
            <button type="button" class="icon-btn" data-edit-site-item="${q.id}" data-type="faq">Edit</button>
            <button type="button" class="icon-btn is-danger" data-del-site-item="${q.id}" data-label="${esc(q.title)}">Delete</button>
          </div>
        </div>
      `).join('') : '<p class="empty-note">No FAQs. Click "+ Add FAQ" to add one.</p>';
    } catch (err) {
      showToast(err.message, true);
    }
  }

  function openSiteItemModal(type, item = null) {
    setAlert('siteItemAlert', '');
    const isFaq = type === 'faq';
    document.getElementById('siteItemModalTitle').textContent = item
      ? (isFaq ? 'Edit FAQ' : 'Edit Feature Card')
      : (isFaq ? 'Add FAQ' : 'Add Feature Card');
    document.getElementById('siteItemTitleLabel').textContent = isFaq ? 'Question *' : 'Feature Title *';
    document.getElementById('siteItemDescLabel').textContent  = isFaq ? 'Answer *' : 'Feature Description *';
    document.getElementById('siteItemId').value    = item ? item.id : '';
    document.getElementById('siteItemType').value  = type;
    document.getElementById('siteItemTitle').value = item ? item.title : '';
    document.getElementById('siteItemDesc').value  = item ? item.description : '';
    document.getElementById('siteItemOrder').value = item ? (item.sort_order ?? 0) : 0;
    openModal('siteItemModal');
  }

  /* -------------------- 3. Couples -------------------- */
  async function loadCouples() {
    const tbody = document.getElementById('couplesTableBody');
    const q = document.getElementById('couplesSearch').value.trim();
    tbody.innerHTML = '<tr><td colspan="6" class="table-empty">Loading couples…</td></tr>';
    try {
      const data = await apiGet('couples', { q });
      if (!data.couples.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-empty">No couples found.</td></tr>';
        return;
      }
      tbody.innerHTML = data.couples.map((c) => {
        const coupleNames = (c.bride_name && c.groom_name) ? `${c.bride_name} & ${c.groom_name}` : c.full_name;
        return `
          <tr>
            <td>
              <div class="cell-primary">${esc(coupleNames)}</div>
              <div class="cell-sub">Account: ${esc(c.full_name)} · Joined ${fmtDate(c.created_at)}</div>
            </td>
            <td>
              <div>${esc(c.email)}</div>
              <div class="cell-sub">${esc(c.phone)}</div>
            </td>
            <td>
              <div>${c.wedding_date ? fmtDate(c.wedding_date) : 'Date not set'}</div>
              <div class="cell-sub">${esc(c.wedding_venue || 'Venue not set')}</div>
            </td>
            <td>
              <div class="cell-primary">${money(c.total_budget)}</div>
              <div class="cell-sub">Spent: ${money(c.spent_budget)}</div>
            </td>
            <td>
              <div><span class="badge badge-rose">Tasks: ${Number(c.tasks_done)}/${Number(c.tasks_total)}</span></div>
              <div class="cell-sub" style="margin-top:4px;">Guests: ${Number(c.guests_confirmed)}/${Number(c.guests_total)} · Vendors: ${Number(c.vendors_total)}</div>
            </td>
            <td>
              <div class="row-actions">
                <button type="button" class="icon-btn" data-view-couple="${c.id}">View</button>
                <button type="button" class="icon-btn" data-edit-couple="${c.id}">Edit</button>
                <button type="button" class="icon-btn is-danger" data-del-couple="${c.id}" data-label="${esc(c.full_name)}">Delete</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  async function openCoupleDetail(id) {
    const body = document.getElementById('coupleDetailBody');
    body.innerHTML = '<p class="empty-note">Loading couple profile…</p>';
    openModal('coupleDetailModal');
    try {
      const data = await apiGet('couple_detail', { id });
      const u = data.user;
      const w = data.wedding_details || {};
      const gs = data.guests_summary || {};
      body.innerHTML = `
        <div class="detail-grid">
          <div class="detail-kv"><div class="detail-k">Account Name</div><div class="detail-v">${esc(u.full_name)}</div></div>
          <div class="detail-kv"><div class="detail-k">Email / Phone</div><div class="detail-v">${esc(u.email)} · ${esc(u.phone)}</div></div>
          <div class="detail-kv"><div class="detail-k">Bride &amp; Groom</div><div class="detail-v">${esc((w.bride_name || '—') + ' & ' + (w.groom_name || '—'))}</div></div>
          <div class="detail-kv"><div class="detail-k">Wedding Date &amp; Type</div><div class="detail-v">${fmtDate(w.wedding_date)} (${esc(w.wedding_type || 'Not set')})</div></div>
          <div class="detail-kv"><div class="detail-k">Venue</div><div class="detail-v">${esc(w.wedding_venue || 'Not set')}</div></div>
          <div class="detail-kv"><div class="detail-k">Budget (Spent / Total)</div><div class="detail-v">${money(w.spent_budget)} / ${money(w.total_budget)}</div></div>
          <div class="detail-kv"><div class="detail-k">Guests RSVP</div><div class="detail-v">${Number(gs.confirmed || 0)} Confirmed / ${Number(gs.total || 0)} Total (${Number(gs.pending || 0)} Pending)</div></div>
          <div class="detail-kv"><div class="detail-k">Registered On</div><div class="detail-v">${fmtDate(u.created_at)}</div></div>
        </div>
        ${w.theme_notes ? `<div class="detail-kv" style="margin-bottom:12px;"><div class="detail-k">Theme Notes</div><div class="detail-v">${esc(w.theme_notes)}</div></div>` : ''}
        <div class="detail-section-title">Recent Tasks (${data.tasks.length})</div>
        ${data.tasks.length ? data.tasks.map((t) => `
          <div class="mini-item" style="margin-bottom:6px;">
            <div class="mini-item-main">
              <div class="mini-item-title">${esc(t.title)}</div>
              <div class="mini-item-sub">${esc(t.category)} · ${fmtDate(t.due_date)} · ${esc(t.priority)}</div>
            </div>
            <span class="badge badge-rose">${esc(t.status)}</span>
          </div>
        `).join('') : '<p class="empty-note">No tasks created.</p>'}
      `;
    } catch (err) {
      body.innerHTML = `<p class="empty-note">${esc(err.message)}</p>`;
    }
  }

  function openNewCoupleModal() {
    setAlert('coupleEditAlert', '');
    document.getElementById('coupleEditTitle').textContent = 'Add Couple Account';
    document.getElementById('editCouplePassLabel').textContent = 'Password *';
    document.getElementById('coupleEditForm').reset();
    document.getElementById('editCoupleId').value = '';
    document.getElementById('editCoupleExpected').value = 0;
    document.getElementById('editCoupleBudget').value = 0;
    openModal('coupleEditModal');
  }

  async function openCoupleEdit(id) {
    setAlert('coupleEditAlert', '');
    document.getElementById('coupleEditTitle').textContent = 'Edit Couple & Wedding Details';
    document.getElementById('editCouplePassLabel').textContent = 'Reset Password (optional)';
    try {
      const data = await apiGet('couple_detail', { id });
      const u = data.user;
      const w = data.wedding_details || {};
      document.getElementById('editCoupleId').value = u.id;
      document.getElementById('editCoupleName').value = u.full_name || '';
      document.getElementById('editCoupleEmail').value = u.email || '';
      document.getElementById('editCouplePhone').value = u.phone || '';
      document.getElementById('editCoupleAddress').value = u.address || '';
      document.getElementById('editCoupleBride').value = w.bride_name || '';
      document.getElementById('editCoupleGroom').value = w.groom_name || '';
      document.getElementById('editCoupleDate').value = w.wedding_date || '';
      document.getElementById('editCoupleType').value = w.wedding_type || '';
      document.getElementById('editCoupleVenue').value = w.wedding_venue || '';
      document.getElementById('editCoupleExpected').value = w.expected_guests || 0;
      document.getElementById('editCoupleBudget').value = w.total_budget || 0;
      document.getElementById('editCoupleThemeNotes').value = w.theme_notes || '';
      document.getElementById('editCouplePass').value = '';
      openModal('coupleEditModal');
    } catch (err) {
      showToast(err.message, true);
    }
  }

  /* -------------------- 4. Vendors -------------------- */
  async function loadVendors() {
    const tbody = document.getElementById('vendorsTableBody');
    const q = document.getElementById('vendorsSearch').value.trim();
    tbody.innerHTML = '<tr><td colspan="6" class="table-empty">Loading vendors…</td></tr>';
    try {
      const data = await apiGet('vendors', { category: state.vendorCategory, q });
      state.vendors = data.vendors;
      state.usersMin = data.users || [];

      if (!data.vendors.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-empty">No vendors match this filter.</td></tr>';
        return;
      }

      tbody.innerHTML = data.vendors.map((v) => `
        <tr>
          <td>
            <div class="cell-primary">${esc(v.name)}</div>
            ${v.notes ? `<div class="cell-sub">${esc(v.notes)}</div>` : ''}
          </td>
          <td><span class="badge badge-rose">${esc(v.category)}</span></td>
          <td>${esc(v.contact)}</td>
          <td class="cell-primary">${money(v.price)}</td>
          <td>
            ${v.owner_name
              ? `<div>${esc(v.owner_name)}</div><div class="cell-sub">${esc(v.owner_email)}</div>`
              : '<span class="badge badge-green">Platform / Wedora Pick</span>'}
          </td>
          <td>
            <div class="row-actions">
              <button type="button" class="icon-btn" data-edit-vendor="${v.id}">Edit</button>
              <button type="button" class="icon-btn is-danger" data-del-vendor="${v.id}" data-label="${esc(v.name)}">Delete</button>
            </div>
          </td>
        </tr>
      `).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  function openVendorModal(vendor = null) {
    setAlert('vendorModalAlert', '');
    document.getElementById('vendorModalTitle').textContent = vendor ? 'Edit Vendor' : 'Add Vendor';
    document.getElementById('vendorId').value = vendor ? vendor.id : '';
    document.getElementById('vendorName').value = vendor ? vendor.name : '';
    document.getElementById('vendorCategory').value = vendor ? vendor.category : 'Photography';
    document.getElementById('vendorPrice').value = vendor ? vendor.price : '';
    document.getElementById('vendorContact').value = vendor ? vendor.contact : '';
    document.getElementById('vendorNotes').value = vendor ? (vendor.notes || '') : '';
    populateUserSelect('vendorOwner', vendor && vendor.user_id ? vendor.user_id : '', true);
    openModal('vendorModal');
  }

  /* -------------------- 5. Tasks -------------------- */
  async function loadTasks() {
    const tbody = document.getElementById('tasksTableBody');
    const q = document.getElementById('tasksSearch').value.trim();
    const status = document.getElementById('tasksStatusFilter').value;
    const priority = document.getElementById('tasksPriorityFilter').value;
    tbody.innerHTML = '<tr><td colspan="7" class="table-empty">Loading tasks…</td></tr>';
    try {
      const data = await apiGet('tasks', { q, status, priority });
      state.tasks = data.tasks;
      state.usersMin = data.users || [];

      if (!data.tasks.length) {
        tbody.innerHTML = '<tr><td colspan="7" class="table-empty">No tasks match this filter.</td></tr>';
        return;
      }
      tbody.innerHTML = data.tasks.map((t) => {
        const prioBadge = t.priority === 'High' ? 'badge-red' : (t.priority === 'Medium' ? 'badge-amber' : 'badge-gray');
        return `
          <tr>
            <td><div class="cell-primary">${esc(t.title)}</div></td>
            <td>
              <div>${esc(t.couple_name || 'Unassigned')}</div>
              <div class="cell-sub">${esc(t.couple_email || '')}</div>
            </td>
            <td>${esc(t.category)}</td>
            <td>${fmtDate(t.due_date)}</td>
            <td><span class="badge ${prioBadge}">${esc(t.priority)}</span></td>
            <td>
              <select class="inline-select" data-task-status="${t.id}">
                <option value="To Do" ${t.status === 'To Do' ? 'selected' : ''}>To Do</option>
                <option value="In Progress" ${t.status === 'In Progress' ? 'selected' : ''}>In Progress</option>
                <option value="Completed" ${t.status === 'Completed' ? 'selected' : ''}>Completed</option>
              </select>
            </td>
            <td>
              <div class="row-actions">
                <button type="button" class="icon-btn" data-edit-task="${t.id}">Edit</button>
                <button type="button" class="icon-btn is-danger" data-del-task="${t.id}" data-label="${esc(t.title)}">Delete</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="7" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  function openTaskModal(task = null) {
    setAlert('taskModalAlert', '');
    document.getElementById('taskModalTitle').textContent = task ? 'Edit Task' : 'Add Task';
    document.getElementById('taskId').value = task ? task.id : '';
    document.getElementById('taskTitle').value = task ? task.title : '';
    document.getElementById('taskCategory').value = task ? task.category : 'General';
    document.getElementById('taskDue').value = task && task.due_date ? task.due_date : '';
    document.getElementById('taskPriority').value = task ? task.priority : 'Medium';
    document.getElementById('taskStatus').value = task ? task.status : 'To Do';
    document.getElementById('taskNotes').value = task ? (task.notes || '') : '';
    populateUserSelect('taskCouple', task && task.user_id ? task.user_id : '', false);
    openModal('taskModal');
  }

  /* -------------------- 6. Guests -------------------- */
  async function loadGuests() {
    const tbody = document.getElementById('guestsTableBody');
    const q        = document.getElementById('guestsSearch').value.trim();
    const side     = document.getElementById('guestsSideFilter').value;
    const rsvp     = document.getElementById('guestsRsvpFilter').value;
    const category = document.getElementById('guestsCatFilter').value;
    tbody.innerHTML = '<tr><td colspan="6" class="table-empty">Loading guests…</td></tr>';
    try {
      const data = await apiGet('guests', { q, side, rsvp, category });
      state.guests = data.guests;
      state.usersMin = data.users || [];

      const c = data.counts || {};
      document.getElementById('gCountTotal').textContent = c.total || 0;
      document.getElementById('gCountConfirmed').textContent = c.confirmed || 0;
      document.getElementById('gCountPending').textContent = c.pending || 0;
      document.getElementById('gCountNotAttending').textContent = c.not_attending || 0;

      if (!data.guests.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-empty">No guests found.</td></tr>';
        return;
      }
      tbody.innerHTML = data.guests.map((g) => {
        const rsvpClass = g.rsvp === 'Confirmed' ? 'badge-green' : (g.rsvp === 'Not Attending' ? 'badge-red' : 'badge-amber');
        return `
          <tr>
            <td>
              <div class="cell-primary">${esc(g.name)}</div>
              <div class="cell-sub">${esc(g.phone || g.email || 'No contact')}</div>
            </td>
            <td>
              <div>${esc(g.couple_name || '—')}</div>
              <div class="cell-sub">${esc(g.couple_email || '')}</div>
            </td>
            <td>
              <div>${esc(g.side)}</div>
              <div class="cell-sub">${esc(g.category)}</div>
            </td>
            <td><span class="badge ${g.invitation === 'Sent' ? 'badge-rose' : 'badge-gray'}">${esc(g.invitation)}</span></td>
            <td><span class="badge ${rsvpClass}">${esc(g.rsvp)}</span></td>
            <td>
              <div class="row-actions">
                <button type="button" class="icon-btn" data-edit-guest="${g.id}">Edit</button>
                <button type="button" class="icon-btn is-danger" data-del-guest="${g.id}" data-label="${esc(g.name)}">Delete</button>
              </div>
            </td>
          </tr>
        `;
      }).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  function openGuestModal(guest = null) {
    setAlert('guestModalAlert', '');
    document.getElementById('guestModalTitle').textContent = guest ? 'Edit Guest' : 'Add Guest';
    document.getElementById('guestId').value = guest ? guest.id : '';
    document.getElementById('guestName').value = guest ? guest.name : '';
    document.getElementById('guestSide').value = guest ? guest.side : 'Bride Side';
    document.getElementById('guestCategory').value = guest ? guest.category : 'Family';
    document.getElementById('guestInvitation').value = guest ? guest.invitation : 'Not Sent';
    document.getElementById('guestRsvp').value = guest ? guest.rsvp : 'Pending';
    document.getElementById('guestPhone').value = guest ? (guest.phone || '') : '';
    document.getElementById('guestEmail').value = guest ? (guest.email || '') : '';
    document.getElementById('guestNotes').value = guest ? (guest.notes || '') : '';
    populateUserSelect('guestCouple', guest && guest.user_id ? guest.user_id : '', false);
    openModal('guestModal');
  }

  /* -------------------- 7. Budget & Payments -------------------- */
  function loadBudgetSection() {
    if (state.budgetSubTab === 'payments') return loadPayments();
    return loadBudgetItems();
  }

  async function loadBudgetItems() {
    const tbody = document.getElementById('budgetTableBody');
    const q = document.getElementById('budgetSearch').value.trim();
    tbody.innerHTML = '<tr><td colspan="6" class="table-empty">Loading budget items…</td></tr>';
    try {
      const data = await apiGet('budget_items', { q });
      state.budgetItems = data.items;
      state.usersMin = data.users || [];

      const s = data.summary || {};
      document.getElementById('budSumEstimated').textContent = money(s.total_estimated);
      document.getElementById('budSumActual').textContent    = money(s.total_actual);
      document.getElementById('budSumPaidCount').textContent = s.paid_count || 0;

      if (!data.items.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-empty">No budget expenses recorded yet.</td></tr>';
        return;
      }
      tbody.innerHTML = data.items.map((item) => `
        <tr>
          <td class="cell-primary">${esc(item.category)}</td>
          <td>
            <div>${esc(item.couple_name || '—')}</div>
            <div class="cell-sub">${esc(item.couple_email || '')}</div>
          </td>
          <td>${money(item.estimated)}</td>
          <td class="cell-primary">${money(item.actual)}</td>
          <td><span class="badge ${Number(item.is_paid) ? 'badge-green' : 'badge-amber'}">${Number(item.is_paid) ? 'Paid' : 'Unpaid'}</span></td>
          <td>
            <div class="row-actions">
              <button type="button" class="icon-btn" data-edit-budget="${item.id}">Edit</button>
              <button type="button" class="icon-btn is-danger" data-del-budget="${item.id}" data-label="${esc(item.category)}">Delete</button>
            </div>
          </td>
        </tr>
      `).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  function openBudgetModal(item = null) {
    setAlert('budgetModalAlert', '');
    document.getElementById('budgetModalTitle').textContent = item ? 'Edit Budget Expense' : 'Add Budget Expense';
    document.getElementById('budgetItemId').value = item ? item.id : '';
    document.getElementById('budgetCategory').value = item ? item.category : '';
    document.getElementById('budgetEstimated').value = item ? item.estimated : 0;
    document.getElementById('budgetActual').value = item ? item.actual : 0;
    document.getElementById('budgetPaid').checked = item ? Boolean(Number(item.is_paid)) : false;
    populateUserSelect('budgetCouple', item && item.user_id ? item.user_id : '', false);
    openModal('budgetModal');
  }

  async function loadPayments() {
    const tbody = document.getElementById('paymentsTableBody');
    const q = document.getElementById('paymentsSearch').value.trim();
    tbody.innerHTML = '<tr><td colspan="6" class="table-empty">Loading payments…</td></tr>';
    try {
      const data = await apiGet('payments', { status: state.paymentStatus, q });
      state.payments = data.payments;
      state.usersMin = data.users || [];

      const sum = data.summary || {};
      document.getElementById('paySumUpcoming').textContent = money(sum.upcoming);
      document.getElementById('paySumOverdue').textContent  = money(sum.overdue);
      document.getElementById('paySumPaid').textContent     = money(sum.paid);

      if (!data.payments.length) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-empty">No payments found.</td></tr>';
        return;
      }
      tbody.innerHTML = data.payments.map((p) => `
        <tr>
          <td>
            <div class="cell-primary">${esc(p.payment_name)}</div>
            ${p.notes ? `<div class="cell-sub">${esc(p.notes)}</div>` : ''}
          </td>
          <td>
            <div>${esc(p.couple_name || '—')}</div>
            <div class="cell-sub">${esc(p.couple_email || '')}</div>
          </td>
          <td class="cell-primary">${money(p.amount)}</td>
          <td>${fmtDate(p.due_date)}</td>
          <td>
            <select class="inline-select" data-payment-status="${p.id}">
              <option value="upcoming" ${p.status === 'upcoming' ? 'selected' : ''}>Upcoming</option>
              <option value="overdue" ${p.status === 'overdue' ? 'selected' : ''}>Overdue</option>
              <option value="paid" ${p.status === 'paid' ? 'selected' : ''}>Paid</option>
            </select>
          </td>
          <td>
            <div class="row-actions">
              <button type="button" class="icon-btn" data-edit-payment="${p.id}">Edit</button>
              <button type="button" class="icon-btn is-danger" data-del-payment="${p.id}" data-label="${esc(p.payment_name)}">Delete</button>
            </div>
          </td>
        </tr>
      `).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  function openPaymentModal(p = null) {
    setAlert('paymentModalAlert', '');
    document.getElementById('paymentModalTitle').textContent = p ? 'Edit Payment' : 'Add Payment';
    document.getElementById('paymentId').value = p ? p.id : '';
    document.getElementById('paymentName').value = p ? p.payment_name : '';
    document.getElementById('paymentAmount').value = p ? p.amount : 0;
    document.getElementById('paymentDue').value = p && p.due_date ? p.due_date : '';
    document.getElementById('paymentStatus').value = p ? p.status : 'upcoming';
    document.getElementById('paymentNotes').value = p ? (p.notes || '') : '';
    populateUserSelect('paymentCouple', p && p.user_id ? p.user_id : '', false);
    openModal('paymentModal');
  }

  /* -------------------- 8. Subscribers -------------------- */
  async function loadSubscribers() {
    const tbody = document.getElementById('subscribersTableBody');
    const q = document.getElementById('subscribersSearch').value.trim();
    tbody.innerHTML = '<tr><td colspan="4" class="table-empty">Loading subscribers…</td></tr>';
    try {
      const data = await apiGet('subscribers', { q });
      state.subscribers = data.subscribers;
      if (!data.subscribers.length) {
        tbody.innerHTML = '<tr><td colspan="4" class="table-empty">No newsletter subscribers yet.</td></tr>';
        return;
      }
      tbody.innerHTML = data.subscribers.map((s) => `
        <tr>
          <td class="cell-primary">${esc(s.email)}</td>
          <td>${esc(s.ip_address || '—')}</td>
          <td>${fmtDate(s.subscribed_at)}</td>
          <td>
            <button type="button" class="icon-btn is-danger" data-del-sub="${s.id}" data-label="${esc(s.email)}">Remove</button>
          </td>
        </tr>
      `).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="4" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  /* -------------------- 9. Admin Settings -------------------- */
  async function loadAdmins() {
    const tbody = document.getElementById('adminsTableBody');
    try {
      const data = await apiGet('admins');
      state.admin = data.current_admin;
      renderAdminHeader(data.current_admin);

      document.getElementById('admProfileName').value = data.current_admin.full_name || '';
      document.getElementById('admProfileEmail').value = data.current_admin.email || '';

      const isSuper = data.current_admin.role === 'Super Admin';
      document.getElementById('openNewAdminBtn').style.display = isSuper ? '' : 'none';

      tbody.innerHTML = data.admins.map((a) => {
        const isSelf = Number(a.id) === Number(data.current_admin.id);
        const activeBadge = Number(a.is_active) === 1
          ? '<span class="badge badge-green">Active</span>'
          : '<span class="badge badge-red">Inactive</span>';
        return `
          <tr>
            <td><div class="cell-primary">${esc(a.full_name)} ${isSelf ? '(You)' : ''}</div></td>
            <td>${esc(a.email)}</td>
            <td><span class="badge badge-rose">${esc(a.role)}</span></td>
            <td>${activeBadge}</td>
            <td>${a.last_login_at ? fmtDate(a.last_login_at) : 'Never'}</td>
            <td>
              ${isSuper && !isSelf ? `
                <div class="row-actions">
                  <button type="button" class="icon-btn" data-toggle-admin="${a.id}">${Number(a.is_active) === 1 ? 'Deactivate' : 'Activate'}</button>
                  <button type="button" class="icon-btn is-danger" data-del-admin="${a.id}" data-label="${esc(a.email)}">Delete</button>
                </div>
              ` : '<span class="cell-sub">—</span>'}
            </td>
          </tr>
        `;
      }).join('');
    } catch (err) {
      tbody.innerHTML = `<tr><td colspan="6" class="table-empty">${esc(err.message)}</td></tr>`;
    }
  }

  /* -------------------- Event Wiring -------------------- */
  function bindEvents() {
    document.querySelectorAll('.sidebar-nav .nav-item').forEach((item) => {
      item.addEventListener('click', (e) => {
        e.preventDefault();
        switchSection(item.dataset.section);
      });
    });

    document.querySelectorAll('[data-jump]').forEach((link) => {
      link.addEventListener('click', (e) => {
        e.preventDefault();
        switchSection(link.dataset.jump);
      });
    });

    const sidebar = document.getElementById('sidebar');
    document.getElementById('hamburgerBtn').addEventListener('click', () => sidebar.classList.toggle('is-open'));

    document.getElementById('refreshBtn').addEventListener('click', () => {
      loadSectionData(state.section);
      showToast('Data refreshed');
    });
    document.getElementById('logoutBtn').addEventListener('click', () => {
      window.location.href = 'php/admin_logout.php';
    });

    document.querySelectorAll('[data-close-modal]').forEach((btn) => {
      btn.addEventListener('click', () => closeModal(btn.dataset.closeModal));
    });
    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => {
      backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) closeModal(backdrop.id);
      });
    });

    document.getElementById('confirmOkBtn').addEventListener('click', async () => {
      if (typeof state.pendingConfirm === 'function') {
        const fn = state.pendingConfirm;
        state.pendingConfirm = null;
        closeModal('confirmModal');
        await fn();
      }
    });

    const debounce = (fn, ms = 250) => {
      let t;
      return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
    };
    document.getElementById('couplesSearch').addEventListener('input', debounce(loadCouples));
    document.getElementById('vendorsSearch').addEventListener('input', debounce(loadVendors));
    document.getElementById('tasksSearch').addEventListener('input', debounce(loadTasks));
    document.getElementById('guestsSearch').addEventListener('input', debounce(loadGuests));
    document.getElementById('budgetSearch').addEventListener('input', debounce(loadBudgetItems));
    document.getElementById('paymentsSearch').addEventListener('input', debounce(loadPayments));
    document.getElementById('subscribersSearch').addEventListener('input', debounce(loadSubscribers));

    document.getElementById('tasksStatusFilter').addEventListener('change', loadTasks);
    document.getElementById('tasksPriorityFilter').addEventListener('change', loadTasks);
    document.getElementById('guestsSideFilter').addEventListener('change', loadGuests);
    document.getElementById('guestsRsvpFilter').addEventListener('change', loadGuests);
    document.getElementById('guestsCatFilter').addEventListener('change', loadGuests);

    /* Home Page Content events */
    document.getElementById('siteSettingsForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('siteSettingsAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_site_settings', payload);
        setAlert('siteSettingsAlert', res.message, 'success');
        showToast(res.message);
      } catch (err) {
        setAlert('siteSettingsAlert', err.message, 'error');
      }
    });
    document.getElementById('openAddFeatureBtn').addEventListener('click', () => openSiteItemModal('feature', null));
    document.getElementById('openAddFaqBtn').addEventListener('click', () => openSiteItemModal('faq', null));

    const handleSiteItemListClick = (e) => {
      const editBtn = e.target.closest('[data-edit-site-item]');
      const delBtn  = e.target.closest('[data-del-site-item]');
      if (editBtn) {
        const id   = Number(editBtn.dataset.editSiteItem);
        const type = editBtn.dataset.type;
        const pool = type === 'feature' ? state.siteFeatures : state.siteFaqs;
        const item = pool.find((x) => Number(x.id) === id);
        if (item) openSiteItemModal(type, item);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delSiteItem);
        confirmAction('Delete Home Item', `Remove "${delBtn.dataset.label}" from the Home page?`, 'Delete', async () => {
          try {
            const res = await apiPost('delete_site_item', { id });
            showToast(res.message);
            loadSiteContent();
          } catch (err) { showToast(err.message, true); }
        });
      }
    };
    document.getElementById('siteFeaturesList').addEventListener('click', handleSiteItemListClick);
    document.getElementById('siteFaqsList').addEventListener('click', handleSiteItemListClick);

    document.getElementById('siteItemForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('siteItemAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_site_item', payload);
        setAlert('siteItemAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('siteItemModal'); loadSiteContent(); }, 550);
      } catch (err) {
        setAlert('siteItemAlert', err.message, 'error');
      }
    });

    /* Couples events */
    document.getElementById('openAddCoupleBtn').addEventListener('click', openNewCoupleModal);
    document.getElementById('couplesTableBody').addEventListener('click', (e) => {
      const viewBtn = e.target.closest('[data-view-couple]');
      const editBtn = e.target.closest('[data-edit-couple]');
      const delBtn  = e.target.closest('[data-del-couple]');
      if (viewBtn) openCoupleDetail(viewBtn.dataset.viewCouple);
      if (editBtn) openCoupleEdit(editBtn.dataset.editCouple);
      if (delBtn) {
        const id = Number(delBtn.dataset.delCouple);
        confirmAction(
          'Delete Couple Account',
          `Delete "${delBtn.dataset.label}" and all their wedding tasks, guests, budget items and payments?`,
          'Delete Couple',
          async () => {
            try {
              const res = await apiPost('delete_couple', { id });
              showToast(res.message);
              loadCouples();
            } catch (err) { showToast(err.message, true); }
          }
        );
      }
    });

    document.getElementById('coupleEditForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('coupleEditAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      const action = payload.id ? 'update_couple' : 'create_couple';
      try {
        const res = await apiPost(action, payload);
        setAlert('coupleEditAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('coupleEditModal'); loadCouples(); }, 600);
      } catch (err) {
        setAlert('coupleEditAlert', err.message, 'error');
      }
    });

    /* Vendors events */
    document.getElementById('vendorCatTabs').addEventListener('click', (e) => {
      const btn = e.target.closest('.tab-pill');
      if (!btn) return;
      state.vendorCategory = btn.dataset.category;
      document.querySelectorAll('#vendorCatTabs .tab-pill').forEach((b) => b.classList.toggle('active', b === btn));
      loadVendors();
    });
    document.getElementById('openAddVendorBtn').addEventListener('click', () => openVendorModal(null));
    document.getElementById('vendorsTableBody').addEventListener('click', (e) => {
      const editBtn = e.target.closest('[data-edit-vendor]');
      const delBtn  = e.target.closest('[data-del-vendor]');
      if (editBtn) {
        const v = state.vendors.find((x) => Number(x.id) === Number(editBtn.dataset.editVendor));
        if (v) openVendorModal(v);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delVendor);
        confirmAction('Delete Vendor', `Remove vendor "${delBtn.dataset.label}"?`, 'Delete Vendor', async () => {
          try {
            const res = await apiPost('delete_vendor', { id });
            showToast(res.message);
            loadVendors();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
    document.getElementById('vendorForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('vendorModalAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_vendor', payload);
        setAlert('vendorModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('vendorModal'); loadVendors(); }, 550);
      } catch (err) {
        setAlert('vendorModalAlert', err.message, 'error');
      }
    });

    /* Tasks events */
    document.getElementById('openAddTaskBtn').addEventListener('click', () => openTaskModal(null));
    document.getElementById('tasksTableBody').addEventListener('change', async (e) => {
      const sel = e.target.closest('[data-task-status]');
      if (!sel) return;
      try {
        const res = await apiPost('update_task_status', { id: Number(sel.dataset.taskStatus), status: sel.value });
        showToast(res.message);
      } catch (err) {
        showToast(err.message, true);
        loadTasks();
      }
    });
    document.getElementById('tasksTableBody').addEventListener('click', (e) => {
      const editBtn = e.target.closest('[data-edit-task]');
      const delBtn  = e.target.closest('[data-del-task]');
      if (editBtn) {
        const t = state.tasks.find((x) => Number(x.id) === Number(editBtn.dataset.editTask));
        if (t) openTaskModal(t);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delTask);
        confirmAction('Delete Task', `Delete task "${delBtn.dataset.label}"?`, 'Delete', async () => {
          try {
            const res = await apiPost('delete_task', { id });
            showToast(res.message);
            loadTasks();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
    document.getElementById('taskForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('taskModalAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_task', payload);
        setAlert('taskModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('taskModal'); loadTasks(); }, 550);
      } catch (err) {
        setAlert('taskModalAlert', err.message, 'error');
      }
    });

    /* Guests events */
    document.getElementById('openAddGuestBtn').addEventListener('click', () => openGuestModal(null));
    document.getElementById('guestsTableBody').addEventListener('click', (e) => {
      const editBtn = e.target.closest('[data-edit-guest]');
      const delBtn  = e.target.closest('[data-del-guest]');
      if (editBtn) {
        const g = state.guests.find((x) => Number(x.id) === Number(editBtn.dataset.editGuest));
        if (g) openGuestModal(g);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delGuest);
        confirmAction('Delete Guest', `Delete guest "${delBtn.dataset.label}"?`, 'Delete', async () => {
          try {
            const res = await apiPost('delete_guest', { id });
            showToast(res.message);
            loadGuests();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
    document.getElementById('guestForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('guestModalAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_guest', payload);
        setAlert('guestModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('guestModal'); loadGuests(); }, 550);
      } catch (err) {
        setAlert('guestModalAlert', err.message, 'error');
      }
    });

    /* Budget & Payments sub-tabs */
    document.getElementById('budgetSubTabs').addEventListener('click', (e) => {
      const btn = e.target.closest('.tab-pill');
      if (!btn) return;
      state.budgetSubTab = btn.dataset.subtab;
      document.querySelectorAll('#budgetSubTabs .tab-pill').forEach((b) => b.classList.toggle('active', b === btn));
      document.getElementById('subpanel-expenses').style.display = state.budgetSubTab === 'expenses' ? '' : 'none';
      document.getElementById('subpanel-payments').style.display = state.budgetSubTab === 'payments' ? '' : 'none';
      loadBudgetSection();
    });

    document.getElementById('openAddBudgetBtn').addEventListener('click', () => openBudgetModal(null));
    document.getElementById('budgetTableBody').addEventListener('click', (e) => {
      const editBtn = e.target.closest('[data-edit-budget]');
      const delBtn  = e.target.closest('[data-del-budget]');
      if (editBtn) {
        const item = state.budgetItems.find((x) => Number(x.id) === Number(editBtn.dataset.editBudget));
        if (item) openBudgetModal(item);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delBudget);
        confirmAction('Delete Expense', `Delete budget expense "${delBtn.dataset.label}"?`, 'Delete', async () => {
          try {
            const res = await apiPost('delete_budget_item', { id });
            showToast(res.message);
            loadBudgetItems();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
    document.getElementById('budgetForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('budgetModalAlert', '');
      const fd = new FormData(e.target);
      const payload = Object.fromEntries(fd.entries());
      payload.is_paid = document.getElementById('budgetPaid').checked ? 1 : 0;
      try {
        const res = await apiPost('save_budget_item', payload);
        setAlert('budgetModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('budgetModal'); loadBudgetItems(); }, 550);
      } catch (err) {
        setAlert('budgetModalAlert', err.message, 'error');
      }
    });

    document.getElementById('paymentStatusTabs').addEventListener('click', (e) => {
      const btn = e.target.closest('.tab-pill');
      if (!btn) return;
      state.paymentStatus = btn.dataset.status;
      document.querySelectorAll('#paymentStatusTabs .tab-pill').forEach((b) => b.classList.toggle('active', b === btn));
      loadPayments();
    });
    document.getElementById('openAddPaymentBtn').addEventListener('click', () => openPaymentModal(null));
    document.getElementById('paymentsTableBody').addEventListener('change', async (e) => {
      const sel = e.target.closest('[data-payment-status]');
      if (!sel) return;
      try {
        const res = await apiPost('update_payment_status', { id: Number(sel.dataset.paymentStatus), status: sel.value });
        showToast(res.message);
        loadPayments();
      } catch (err) {
        showToast(err.message, true);
        loadPayments();
      }
    });
    document.getElementById('paymentsTableBody').addEventListener('click', (e) => {
      const editBtn = e.target.closest('[data-edit-payment]');
      const delBtn  = e.target.closest('[data-del-payment]');
      if (editBtn) {
        const p = state.payments.find((x) => Number(x.id) === Number(editBtn.dataset.editPayment));
        if (p) openPaymentModal(p);
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delPayment);
        confirmAction('Delete Payment', `Delete payment "${delBtn.dataset.label}"?`, 'Delete', async () => {
          try {
            const res = await apiPost('delete_payment', { id });
            showToast(res.message);
            loadPayments();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
    document.getElementById('paymentForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('paymentModalAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('save_payment', payload);
        setAlert('paymentModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('paymentModal'); loadPayments(); }, 550);
      } catch (err) {
        setAlert('paymentModalAlert', err.message, 'error');
      }
    });

    /* Subscribers events */
    document.getElementById('openAddSubscriberBtn').addEventListener('click', () => {
      setAlert('subscriberModalAlert', '');
      document.getElementById('subscriberForm').reset();
      openModal('subscriberModal');
    });
    document.getElementById('subscriberForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('subscriberModalAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('add_subscriber', payload);
        setAlert('subscriberModalAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('subscriberModal'); loadSubscribers(); }, 550);
      } catch (err) {
        setAlert('subscriberModalAlert', err.message, 'error');
      }
    });
    document.getElementById('subscribersTableBody').addEventListener('click', (e) => {
      const delBtn = e.target.closest('[data-del-sub]');
      if (!delBtn) return;
      const id = Number(delBtn.dataset.delSub);
      confirmAction('Remove Subscriber', `Remove "${delBtn.dataset.label}" from newsletter?`, 'Remove', async () => {
        try {
          const res = await apiPost('delete_subscriber', { id });
          showToast(res.message);
          loadSubscribers();
        } catch (err) { showToast(err.message, true); }
      });
    });
    document.getElementById('exportSubscribersBtn').addEventListener('click', () => {
      if (!state.subscribers.length) {
        showToast('No subscribers to export.', true);
        return;
      }
      const rows = [['Email', 'IP Address', 'Subscribed At']].concat(
        state.subscribers.map((s) => [s.email, s.ip_address || '', s.subscribed_at || ''])
      );
      const csv = rows.map((r) => r.map((v) => `"${String(v).replace(/"/g, '""')}"`).join(',')).join('\n');
      const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `wedora-subscribers-${new Date().toISOString().slice(0, 10)}.csv`;
      a.click();
      URL.revokeObjectURL(a.href);
    });

    /* Admin settings events */
    document.getElementById('adminProfileForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('admProfileAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('update_admin_profile', payload);
        setAlert('admProfileAlert', res.message, 'success');
        showToast(res.message);
        loadAdmins();
      } catch (err) {
        setAlert('admProfileAlert', err.message, 'error');
      }
    });
    document.getElementById('adminPasswordForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('admPasswordAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('change_admin_password', payload);
        setAlert('admPasswordAlert', res.message, 'success');
        showToast(res.message);
        e.target.reset();
      } catch (err) {
        setAlert('admPasswordAlert', err.message, 'error');
      }
    });
    document.getElementById('openNewAdminBtn').addEventListener('click', () => {
      setAlert('newAdminAlert', '');
      document.getElementById('newAdminForm').reset();
      openModal('newAdminModal');
    });
    document.getElementById('newAdminForm').addEventListener('submit', async (e) => {
      e.preventDefault();
      setAlert('newAdminAlert', '');
      const payload = Object.fromEntries(new FormData(e.target).entries());
      try {
        const res = await apiPost('create_admin', payload);
        setAlert('newAdminAlert', res.message, 'success');
        showToast(res.message);
        setTimeout(() => { closeModal('newAdminModal'); loadAdmins(); }, 600);
      } catch (err) {
        setAlert('newAdminAlert', err.message, 'error');
      }
    });
    document.getElementById('adminsTableBody').addEventListener('click', async (e) => {
      const toggleBtn = e.target.closest('[data-toggle-admin]');
      const delBtn    = e.target.closest('[data-del-admin]');
      if (toggleBtn) {
        try {
          const res = await apiPost('toggle_admin_status', { id: Number(toggleBtn.dataset.toggleAdmin) });
          showToast(res.message);
          loadAdmins();
        } catch (err) { showToast(err.message, true); }
      }
      if (delBtn) {
        const id = Number(delBtn.dataset.delAdmin);
        confirmAction('Delete Admin Account', `Delete administrator "${delBtn.dataset.label}"?`, 'Delete Admin', async () => {
          try {
            const res = await apiPost('delete_admin', { id });
            showToast(res.message);
            loadAdmins();
          } catch (err) { showToast(err.message, true); }
        });
      }
    });
  }

  /* -------------------- Init -------------------- */
  bindEvents();
  const initialHash = (window.location.hash || '#overview').replace('#', '');
  switchSection(sectionMeta[initialHash] ? initialHash : 'overview');
})();
