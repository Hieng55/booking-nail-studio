(() => {
  'use strict';

  const API = 'api.php';
  const SALON_TIME_ZONE = 'America/New_York';
  const PAGE = document.body.dataset.adminPage || 'calendar';
  const $ = selector => document.querySelector(selector);
  const escapeHtml = value => String(value ?? '').replace(/[&<>'"]/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[character]));
  const localDate = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');
  let salonServerEpochMs = null;
  let salonClockStartedAt = 0;
  const syncSalonClock = data => {
    const epoch = Number(data?.serverEpochMs);
    if (!Number.isFinite(epoch) || epoch <= 0) return false;
    salonServerEpochMs = epoch;
    salonClockStartedAt = performance.now();
    return true;
  };
  const salonNow = () => salonServerEpochMs === null ? null : new Date(salonServerEpochMs + (performance.now() - salonClockStartedAt));
  const salonDate = () => {
    const now = salonNow();
    if (!now) throw new Error('Salon clock is not synchronized.');
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: SALON_TIME_ZONE, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(now).filter(part => part.type !== 'literal').map(part => [part.type, part.value]));
    return new Date(`${parts.year}-${parts.month}-${parts.day}T12:00:00`);
  };
  const salonDateTime = (date, options = {}) => new Intl.DateTimeFormat('en-US', { timeZone: SALON_TIME_ZONE, ...options }).format(date || salonNow());
  const updateSalonClock = () => { const now=salonNow(); if ($('#today-label')&&now) $('#today-label').textContent = salonDateTime(now, { weekday: 'long', month: 'long', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }); };
  const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
  const DEFAULT_LOGO = 'assets/images/nail-studio-logo.png';

  let token = sessionStorage.getItem('royal_admin') || '';
  let services = [];
  let categories = [];
  let currentBookings = [];
  let currentDate = '';
  let currentEndDate = '';
  let periodMode = $('#admin-period')?.value || 'day';
  let statusFilter = 'all';
  let searchFilter = '';
  let searchTimer = 0;
  let specialClosures = [];
  let bookingsVersion = '';
  let bookingsLoading = false;
  let bookingsReloadPending = false;
  let cleanupPreview = null;
  let cleanupBounds = null;
  let cleanupRefreshTimer = 0;
  let rangePicker = null;

  async function api(action, options = {}) {
    const response = await fetch(`${API}${options.method ? '' : `?action=${action}${options.query || ''}`}`, {
      ...options,
      headers: { 'Content-Type': 'application/json', 'X-Admin-Token': token, ...options.headers }
    });
    const raw = await response.text();
    let data;
    try {
      data = JSON.parse(raw);
    } catch (error) {
      console.error('Admin API returned a non-JSON response.', error);
      throw new Error('The service is temporarily unavailable. Please try again later.');
    }
    if (response.status === 401) {
      logout(false);
      throw new Error('Session expired.');
    }
    if (!response.ok) throw new Error(data.message || 'The request could not be completed.');
    return data;
  }

  function applyAdminBranding(settings = {}) {
    const logoUrl = settings.logoUrl || DEFAULT_LOGO;
    document.querySelectorAll('.admin-logo, .admin-brand img').forEach(image => { image.src = logoUrl; });
    if ($('#logo-preview')) $('#logo-preview').src = logoUrl;
  }

  async function loadPublicBranding() {
    try {
      const response = await fetch(`${API}?action=settings`, { headers: { Accept: 'application/json' } });
      if (response.ok) { const data=await response.json(); syncSalonClock(data); updateSalonClock(); applyAdminBranding(data.settings || {}); }
    } catch (_) {}
  }

  function toast(message, icon = 'success') {
    if (window.Swal) {
      window.Swal.fire({ toast: true, position: 'top-end', icon, title: message, showConfirmButton: false, timer: 2400, timerProgressBar: true });
      return;
    }
    const element = $('#admin-toast');
    if (!element) return;
    element.textContent = message;
    element.classList.add('show');
    setTimeout(() => element.classList.remove('show'), 2200);
  }

  async function confirmAction(title, text) {
    if (!window.Swal) return confirm(text);
    const result = await window.Swal.fire({ icon: 'warning', title, text, showCancelButton: true, confirmButtonText: 'Delete', cancelButtonText: 'Cancel', confirmButtonColor: '#b94b45', cancelButtonColor: '#75695f', reverseButtons: true });
    return result.isConfirmed;
  }

  async function login(event) {
    event.preventDefault();
    $('#login-error').textContent = '';
    try {
      const response = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action: 'login', password: event.target.password.value }) });
      const raw = await response.text();
      let data;
      try {
        data = JSON.parse(raw);
      } catch (error) {
        console.error('Login API returned a non-JSON response.', error);
        throw new Error('The service is temporarily unavailable. Please try again later.');
      }
      if (!response.ok) throw new Error(data.message || 'Incorrect password');
      token = data.token;
      sessionStorage.setItem('royal_admin', token);
      document.documentElement.classList.add('admin-session-pending');
      event.target.reset();
      await showAdmin();
    } catch (error) {
      $('#login-error').textContent = error.message || 'Unable to sign in right now.';
    }
  }

  function logout(notifyServer = true) {
    const logoutToken = token;
    if (notifyServer && logoutToken) {
      fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Admin-Token': logoutToken }, body: JSON.stringify({ action: 'logout' }) }).catch(() => {});
    }
    token = '';
    sessionStorage.removeItem('royal_admin');
    document.documentElement.classList.remove('admin-session-pending');
    $('#admin-shell')?.classList.remove('active');
    if ($('#login-screen')) $('#login-screen').style.display = 'grid';
  }

  function renderDataHealthNotice(health) {
    const existing = $('#admin-data-health-notice');
    if (!health || health.state === 'healthy') { existing?.remove(); return; }
    const main = document.querySelector('.admin-shell main');
    if (!main) return;
    const notice = existing || document.createElement('a');
    notice.id = 'admin-data-health-notice';
    notice.className = `admin-data-health-notice ${health.state}`;
    notice.href = 'admin-data.html';
    notice.innerHTML = `<strong>Booking data ${health.state === 'critical' ? 'needs attention' : 'is growing'}</strong><span>${Number(health.usedPercent).toFixed(2)}% of the safe operating capacity is in use. Review Data &amp; Storage.</span>`;
    if (!existing) main.querySelector('header')?.insertAdjacentElement('afterend', notice);
  }

  async function showAdmin() {
    try {
      const verification = await api('verify');
      if (!syncSalonClock(verification)) throw new Error('Unable to synchronize salon time.');
      updateSalonClock();
      if ($('#closure-date')) $('#closure-date').min = localDate(salonDate());
      $('#login-screen').style.display = 'none';
      $('#admin-shell').classList.add('active');
      document.documentElement.classList.remove('admin-session-pending');
      renderDataHealthNotice(verification.dataHealth);
      if (PAGE === 'services') { await loadCategories(); await loadServices(); }
      if (PAGE === 'settings') await loadSettings();
      if (PAGE === 'calendar') { await loadServices(); setDate(salonDate()); }
      if (PAGE === 'data') await loadDataStatus();
      if (PAGE === 'cleanup') await loadCleanupPage();
    } catch (_) {
      logout(false);
    }
  }

  const dateValue = value => new Date(`${value.length === 7 ? `${value}-01` : value}T12:00:00`);

  function weekStart(date) {
    const start = new Date(date);
    start.setDate(start.getDate() - ((start.getDay() + 6) % 7));
    return start;
  }

  function formatCalendarValue(value, monthOnly = false) {
    const parts = String(value).split('-').map(Number);
    if (parts.length < 2 || !parts[0] || !parts[1]) return '—';
    const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] || 1, 16));
    return new Intl.DateTimeFormat('en-US', { timeZone: SALON_TIME_ZONE, ...(monthOnly ? { month: 'short', year: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' }) }).format(date);
  }

  function updateDateRangeTrigger(range) {
    const trigger = $('#admin-date-range-trigger');
    if (!trigger) return;
    const month = periodMode === 'month';
    $('#admin-date-start-label').textContent = month ? 'Month' : range ? 'Start' : 'Date';
    $('#admin-date-start-value').textContent = formatCalendarValue(currentDate, month);
    $('#admin-date-range-arrow').hidden = !range;
    $('#admin-date-end-display').hidden = !range;
    if (range) $('#admin-date-end-value').textContent = formatCalendarValue(currentEndDate);
    trigger.setAttribute('aria-label', range ? `Choose date range, ${formatCalendarValue(currentDate)} to ${formatCalendarValue(currentEndDate)}` : `Choose ${month ? 'month' : 'date'}, ${formatCalendarValue(currentDate, month)}`);
  }

  function updateCleanupRangeTrigger() {
    const trigger = $('#cleanup-date-range-trigger');
    const form = $('#cleanup-form');
    if (!trigger || !form) return;
    const start = form.elements.from.value;
    const end = form.elements.to.value;
    $('#cleanup-date-start-value').textContent = formatCalendarValue(start);
    $('#cleanup-date-end-value').textContent = formatCalendarValue(end);
    trigger.setAttribute('aria-label', `Choose cleanup date range, ${formatCalendarValue(start)} to ${formatCalendarValue(end)}`);
  }

  function setDate(date, shouldLoad = true) {
    const dateInput = $('#admin-date');
    if (!dateInput) return;
    const endInput = $('#admin-end-date');
    const toolbar = $('#appointment-toolbar');
    const all = periodMode === 'all';
    const week = periodMode === 'week';
    const custom = periodMode === 'custom';
    const range = week || custom;
    const selected = new Date(date);

    currentDate = periodMode === 'month' ? localDate(selected).slice(0, 7) : localDate(selected);
    dateInput.type = periodMode === 'month' ? 'month' : 'date';
    dateInput.value = currentDate;
    dateInput.readOnly = range;
    $('.period-dates').hidden = all;
    $('#prev-day').hidden = all;
    $('#next-day').hidden = all;

    if (week || custom) {
      if (!currentEndDate || currentEndDate < currentDate) {
        const end = new Date(selected);
        end.setDate(end.getDate() + 6);
        currentEndDate = localDate(end);
      }
      endInput.value = currentEndDate;
    } else {
      currentEndDate = '';
    }

    endInput.readOnly = true;
    endInput.setAttribute('aria-label', 'End date');
    toolbar.classList.toggle('all-mode', all);
    toolbar.classList.toggle('range-mode', range);
    updateDateRangeTrigger(range);
    if (shouldLoad) loadBookings();
  }

  function changePeriod(mode) {
    const base = currentDate ? dateValue(currentDate) : salonDate();
    periodMode = mode;
    if (mode === 'week' || mode === 'custom') currentEndDate = '';
    setDate(base);
  }

  function shiftPeriod(amount) {
    const base = dateValue(currentDate);
    if (periodMode === 'month') base.setMonth(base.getMonth() + amount);
    else if (periodMode === 'week' || periodMode === 'custom') {
      const end = dateValue(currentEndDate);
      const length = Math.max(1, Math.round((end - base) / 86400000) + 1);
      base.setDate(base.getDate() + amount * length);
      end.setDate(end.getDate() + amount * length);
      currentEndDate = localDate(end);
    } else base.setDate(base.getDate() + amount);
    setDate(base);
  }

  function openPeriodPicker(event) {
    const input = event.currentTarget;
    if (typeof input.showPicker === 'function') {
      try { input.showPicker(); } catch (_) { input.focus(); }
    } else input.focus();
  }

  const sameCalendarDay = (left, right) => left && right && localDate(left) === localDate(right);

  function closeRangePicker() {
    if (!rangePicker) return;
    rangePicker.element.remove();
    rangePicker = null;
  }

  function positionRangePicker() {
    if (!rangePicker) return;
    const { element, anchor } = rangePicker;
    const rect = anchor.getBoundingClientRect();
    const width = Math.min(320, window.innerWidth - 20);
    element.style.width = `${width}px`;
    const left = Math.max(10, Math.min(rect.left, window.innerWidth - width - 10));
    const measuredHeight = element.offsetHeight || 360;
    const below = rect.bottom + 8;
    const top = below + measuredHeight <= window.innerHeight - 10 ? below : Math.max(10, rect.top - measuredHeight - 8);
    element.style.left = `${left}px`;
    element.style.top = `${top}px`;
  }

  function renderRangePicker() {
    if (!rangePicker) return;
    const { element, month, start, end, mode, phase } = rangePicker;
    const monthLabel = salonDateTime(month, { month: 'short', year: 'numeric' }).toUpperCase();
    const first = new Date(month.getFullYear(), month.getMonth(), 1, 12);
    const gridStart = new Date(first);
    gridStart.setDate(1 - ((first.getDay() + 6) % 7));
    const days = Array.from({ length: 42 }, (_, index) => { const date = new Date(gridStart); date.setDate(gridStart.getDate() + index); return date; });
    const selectingRange = mode === 'week' || mode === 'custom';
    const rangeStart = mode !== 'month' && start ? dateValue(start) : null;
    const rangeEnd = selectingRange && end ? dateValue(end) : rangeStart;
    const help = mode === 'day' ? 'Choose a date.' : mode === 'month' ? 'Choose a start date to switch to Date range.' : phase === 'end' ? 'Now choose the end date.' : phase === 'done' ? 'Review the range, then apply.' : 'Choose the start date.';
    const summary = selectingRange ? `<div class="range-calendar-selection"><span class="${phase === 'start' ? 'active' : ''}"><small>Start</small><strong>${start ? escapeHtml(formatCalendarValue(start)) : 'Choose'}</strong></span><i aria-hidden="true">→</i><span class="${phase === 'end' ? 'active' : ''}"><small>End</small><strong>${end ? escapeHtml(formatCalendarValue(end)) : 'Choose'}</strong></span></div>` : '';
    const apply = selectingRange ? `<button class="range-calendar-apply" type="button" data-range-apply ${!start || !end ? 'disabled' : ''}>Apply range</button>` : '';
    element.innerHTML = `${summary}<div class="range-calendar-head"><strong>${escapeHtml(monthLabel)}</strong><div><button type="button" data-range-month="-1" aria-label="Previous month">←</button><button type="button" data-range-month="1" aria-label="Next month">→</button><button type="button" data-range-close aria-label="Close calendar">×</button></div></div><div class="range-calendar-weekdays" aria-hidden="true"><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span><span>Su</span></div><div class="range-calendar-days">${days.map(date => { const value = localDate(date); const outside = date.getMonth() !== month.getMonth(); const inRange = rangeStart && rangeEnd && date >= rangeStart && date <= rangeEnd; const classes = [outside ? 'outside' : '', inRange ? 'in-range' : '', sameCalendarDay(date, rangeStart) ? 'range-start' : '', sameCalendarDay(date, rangeEnd) ? 'range-end' : '', sameCalendarDay(date, salonDate()) ? 'is-today' : ''].filter(Boolean).join(' '); return `<button type="button" data-range-date="${value}" class="${classes}" aria-label="${escapeHtml(formatCalendarValue(value))}">${date.getDate()}</button>`; }).join('')}</div><p class="range-calendar-help">${help}</p>${apply}`;
    element.querySelectorAll('[data-range-month]').forEach(button => button.onclick = () => { rangePicker.month.setMonth(rangePicker.month.getMonth() + Number(button.dataset.rangeMonth)); renderRangePicker(); });
    element.querySelector('[data-range-close]').onclick = closeRangePicker;
    element.querySelectorAll('[data-range-date]').forEach(button => button.onclick = () => selectRangeDate(button.dataset.rangeDate));
    if (element.querySelector('[data-range-apply]')) element.querySelector('[data-range-apply]').onclick = () => applyRangeSelection(rangePicker.start, rangePicker.end);
    positionRangePicker();
  }

  function applyRangeSelection(start, end) {
    if (!rangePicker) return;
    const { context, startInput, endInput } = rangePicker;
    startInput.value = start;
    endInput.value = end;
    if (context === 'calendar') {
      currentEndDate = end;
      setDate(dateValue(start));
    } else {
      updateCleanupRangeTrigger();
      startInput.dispatchEvent(new Event('change', { bubbles: true }));
      endInput.dispatchEvent(new Event('change', { bubbles: true }));
    }
    closeRangePicker();
  }

  function selectRangeDate(value) {
    if (!rangePicker) return;
    if (rangePicker.mode === 'day') {
      applyRangeSelection(value, value);
      return;
    }
    if (rangePicker.mode === 'month') {
      periodMode = 'week';
      if ($('#admin-period')) $('#admin-period').value = 'week';
      currentEndDate = '';
      setDate(dateValue(value), false);
      currentEndDate = '';
      $('#admin-end-date').value = '';
      updateDateRangeTrigger(true);
      rangePicker.mode = 'week';
      rangePicker.start = value;
      rangePicker.end = '';
      rangePicker.phase = 'end';
      const selected = dateValue(value);
      rangePicker.month = new Date(selected.getFullYear(), selected.getMonth(), 1, 12);
      renderRangePicker();
      return;
    }
    if (rangePicker.phase === 'start' || rangePicker.phase === 'done') {
      rangePicker.start = value;
      rangePicker.end = '';
      rangePicker.phase = 'end';
      const selected = dateValue(value);
      rangePicker.month = new Date(selected.getFullYear(), selected.getMonth(), 1, 12);
      renderRangePicker();
      return;
    }
    const start = value < rangePicker.start ? value : rangePicker.start;
    const end = value < rangePicker.start ? rangePicker.start : value;
    rangePicker.start = start;
    rangePicker.end = end;
    rangePicker.phase = 'done';
    renderRangePicker();
  }

  function openRangePicker({ anchor, startInput, endInput, mode, context, phase = 'start' }) {
    closeRangePicker();
    const selected = anchor.value || startInput.value || localDate(salonDate());
    const element = document.createElement('div');
    element.className = 'date-range-popover';
    element.setAttribute('role', 'dialog');
    element.setAttribute('aria-label', 'Choose date range');
    document.body.appendChild(element);
    const selectedDate = dateValue(selected);
    rangePicker = { element, anchor, startInput, endInput, mode, context, phase: mode === 'week' || mode === 'custom' ? 'start' : phase, start: startInput.value, end: endInput.value, month: new Date(selectedDate.getFullYear(), selectedDate.getMonth(), 1, 12) };
    renderRangePicker();
    anchor.blur();
    (element.querySelector('.range-start') || element.querySelector('[data-range-date]'))?.focus({ preventScroll: true });
  }

  function applyBookingFilter() {
    const items = statusFilter === 'all' ? currentBookings : currentBookings.filter(item => item.status === statusFilter);
    renderBookings(items);
  }

  function updateCalendarStatusCounts() {
    document.querySelectorAll('#calendar-status-filter option').forEach(option => {
      const status = option.value;
      const count = status === 'all' ? currentBookings.length : currentBookings.filter(item => item.status === status).length;
      option.textContent = `${option.dataset.label} (${count})`;
    });
  }

  async function loadBookings() {
    if (!$('#appointments')) return;
    if (bookingsLoading) { bookingsReloadPending = true; return; }
    bookingsLoading = true;
    bookingsReloadPending = false;
    try {
      const query = searchFilter ? `&search=${encodeURIComponent(searchFilter)}` : periodMode === 'all' ? '&all=1' : periodMode === 'month' ? `&month=${currentDate}` : periodMode === 'week' || periodMode === 'custom' ? `&from=${currentDate}&to=${currentEndDate}` : `&date=${currentDate}`;
      const data = await api('bookings', { query });
      currentBookings = data.bookings || [];
      applyBookingFilter();
      const stamp = $('#calendar-last-updated');
      if (stamp) stamp.textContent = `Last updated ${salonDateTime(salonNow(), { hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short' })}`;
    } catch (error) {
      $('#appointments').innerHTML = `<p class="empty">${escapeHtml(error.message)}</p>`;
    } finally { bookingsLoading = false; if (bookingsReloadPending) { bookingsReloadPending = false; loadBookings(); } }
  }

  async function pollBookingsVersion(force = false) {
    if (PAGE !== 'calendar' || document.visibilityState !== 'visible' || document.querySelector('dialog[open]') || bookingsLoading) return;
    try {
      const data = await api('bookings_version');
      syncSalonClock(data);
      updateSalonClock();
      renderDataHealthNotice(data.dataHealth);
      if (force || (bookingsVersion && data.version !== bookingsVersion)) await loadBookings();
      bookingsVersion = data.version || '';
    } catch (_) {}
  }

  const sortBookings = (first, second) => (first.date || '').localeCompare(second.date || '') || (first.time || '').localeCompare(second.time || '');

  function bookingPrice(booking) {
    if (booking.finalTotal !== null && booking.finalTotal !== undefined && booking.finalTotal !== '') return { label: 'Final', value: `$${Number(booking.finalTotal).toFixed(2).replace(/\.00$/, '')}` };
    if (booking.total === null || booking.total === undefined || booking.pricingStatus === 'contact') return { label: 'Price', value: 'Contact us' };
    return { label: 'Estimated', value: `$${Number(booking.total).toFixed(2).replace(/\.00$/, '')}+` };
  }

  function servicePrice(service) {
    if (service.priceLabel) return service.priceLabel;
    const value = Number(service.price ?? 0).toFixed(2).replace(/\.00$/, '');
    return `$${value}+`;
  }

  function bookingCard(booking, compact = false) {
    const status = String(booking.status || 'pending');
    const initial = String(booking.name || '?').trim().charAt(0).toUpperCase();
    const price = bookingPrice(booking);
    const history = Array.isArray(booking.changeHistory) ? booking.changeHistory.filter(change => change.source === 'customer') : [];
    const latestChange = history[history.length - 1];
    const changeNotice = latestChange ? `<div class="customer-change"><strong>Customer updated this Pending appointment (${Number(booking.customerEditCount || history.length)}/3)</strong><span>Previous: ${escapeHtml(formatBookingDate(latestChange.from.date))} at ${escapeHtml(formatTime(latestChange.from.time))}</span><span>Current: ${escapeHtml(formatBookingDate(booking.date))} at ${escapeHtml(formatTime(booking.time))}</span><span>Services: ${(booking.services || []).map(service => escapeHtml(service.name)).join(', ')}</span></div>` : '';
    const actions = `<div class="appt-actions"><label class="status-control"><span>Status</span><select class="status-select" data-id="${escapeHtml(booking.id)}" data-status="${escapeHtml(status)}">${['pending', 'confirmed', 'completed', 'cancelled'].map(option => `<option value="${option}" ${option === status ? 'selected' : ''}>${option[0].toUpperCase() + option.slice(1)}</option>`).join('')}</select></label><button class="edit-booking" data-id="${escapeHtml(booking.id)}">Edit</button><button class="icon-button delete-booking" data-id="${escapeHtml(booking.id)}">Delete</button></div>`;
    const fullDetails=`<div class="appt-card-head"><div class="appt-time"><strong>${formatTime(booking.time)}</strong><small>#${escapeHtml(booking.code)}</small></div></div>${changeNotice}<div class="client"><span class="client-avatar">${escapeHtml(initial)}</span><div class="client-info"><strong>${escapeHtml(booking.name)}</strong>${booking.email ? `<a href="mailto:${escapeHtml(booking.email)}">${escapeHtml(booking.email)}</a>` : '<span>No email provided</span>'}<a href="tel:${escapeHtml(booking.phone)}">${escapeHtml(booking.phone)}</a></div></div><div class="appt-services"><div class="appt-service-head"><small>Services</small><span class="appt-price"><small>${escapeHtml(price.label)}</small><strong>${escapeHtml(price.value)}</strong></span></div><div class="service-tags">${(booking.services || []).map(service => `<span class="service-tag">${escapeHtml(service.name)}<b>${escapeHtml(servicePrice(service))}</b></span>`).join('')}</div>${booking.note ? `<p class="appt-note">“${escapeHtml(booking.note)}”</p>` : ''}</div>${actions}`;
    if(compact)return`<details class="appointment appointment-compact ${escapeHtml(status)}"><summary><span class="compact-visit"><strong>${escapeHtml(formatBookingDate(booking.date))}</strong><small>${escapeHtml(formatTime(booking.time))} · #${escapeHtml(booking.code)}</small></span><span class="compact-client"><strong>${escapeHtml(booking.name)}</strong><small>${escapeHtml(booking.phone)}</small></span><span class="status-badge ${escapeHtml(status)}">${escapeHtml(status)}</span><span class="compact-toggle">View details</span></summary><div class="appointment-expanded">${fullDetails}</div></details>`;
    return `<article class="appointment ${escapeHtml(status)}">${fullDetails}</article>`;
  }

  function formatBookingDate(value) {
    return new Intl.DateTimeFormat('en-US', { weekday: 'long', month: 'long', day: 'numeric' }).format(new Date(`${value}T12:00:00`));
  }

  function renderBookings(items) {
    const active = currentBookings.filter(item => item.status !== 'cancelled');
    const pending = currentBookings.filter(item => item.status === 'pending');
    const revenue = active.reduce((total, item) => total + Number(item.finalTotal ?? item.total ?? 0), 0);
    const compact = periodMode === 'all' || Boolean(searchFilter);
    const sorted = compact ? items.slice() : items.slice().sort(sortBookings);
    $('#appointments').classList.toggle('compact-list', compact);

    if (PAGE === 'calendar') updateCalendarStatusCounts();

    if ($('#stat-count')) $('#stat-count').textContent = active.length;
    if ($('#stat-pending')) $('#stat-pending').textContent = pending.length;
    if ($('#stat-revenue')) $('#stat-revenue').textContent = `$${Math.round(revenue * 100) / 100}`;

    if (!sorted.length) {
      if (searchFilter) {
        const statusText = statusFilter !== 'all' ? `${statusFilter} ` : '';
        $('#appointments').innerHTML = `<p class="empty">No ${statusText}appointments match “${escapeHtml(searchFilter)}”.</p>`;
        return;
      }
      const statusText = statusFilter !== 'all' ? `${statusFilter} ` : '';
      const periodLabel = periodMode === 'custom' ? 'date range' : periodMode;
      $('#appointments').innerHTML = `<p class="empty">No ${statusText}appointments for this ${periodLabel}.</p>`;
    } else if (compact) {
      $('#appointments').innerHTML = sorted.map(booking => bookingCard(booking, true)).join('');
    } else if (periodMode !== 'day') {
      const groups = sorted.reduce((all, item) => { if (!all[item.date]) all[item.date] = []; all[item.date].push(item); return all; }, {});
      $('#appointments').innerHTML = Object.entries(groups).map(([date, bookings]) => `<section class="appointment-day"><div class="appointment-date"><strong>${escapeHtml(formatBookingDate(date))}</strong><span>${bookings.length} appointment${bookings.length === 1 ? '' : 's'}</span></div><div class="appointment-list">${bookings.map(bookingCard).join('')}</div></section>`).join('');
    } else {
      $('#appointments').innerHTML = sorted.map(bookingCard).join('');
    }

    document.querySelectorAll('.status-select').forEach(element => element.addEventListener('change', () => { const previous = element.dataset.status; element.dataset.status = element.value; updateBooking(element.dataset.id, element.value, element, previous); }));
    document.querySelectorAll('.edit-booking').forEach(element => element.addEventListener('click', () => openBookingEditor(element.dataset.id)));
    document.querySelectorAll('.delete-booking').forEach(element => element.addEventListener('click', () => deleteBooking(element.dataset.id)));
  }

  function formatTime(time) {
    const [hour, minute] = time.split(':').map(Number);
    return `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour >= 12 ? 'PM' : 'AM'}`;
  }

  async function updateBooking(id, status, select, previousStatus) {
    try {
      await api('update_booking', { method: 'POST', body: JSON.stringify({ action: 'update_booking', id, status }) });
      toast('Appointment updated');
      loadBookings();
    } catch (error) {
      if (select) { select.value = previousStatus; select.dataset.status = previousStatus; }
      toast(error.message, 'error');
    }
  }

  function openBookingEditor(id) {
    const booking = currentBookings.find(item => String(item.id) === String(id));
    if (!booking) return;
    const form = $('#booking-form');
    form.reset();
    form.elements.id.value = booking.id || '';
    form.elements.name.value = booking.name || '';
    form.elements.phone.value = booking.phone || '';
    form.elements.email.value = booking.email || '';
    form.elements.date.value = booking.date || '';
    form.elements.time.value = booking.time || '';
    form.elements.finalTotal.value = booking.finalTotal ?? '';
    form.elements.note.value = booking.note || '';
    const selectedIds = new Set((booking.services || []).map(service => String(service.id)));
    const options = services.slice();
    (booking.services || []).forEach(service => { if (!options.some(option => String(option.id) === String(service.id))) options.push(service); });
    const serviceGroups = options.reduce((groups, service) => { const category = String(service.category || 'Archived / Other Services'); if (!groups.has(category)) groups.set(category, []); groups.get(category).push(service); return groups; }, new Map());
    $('#booking-service-options').innerHTML = [...serviceGroups].map(([category, categoryServices]) => `<section class="booking-service-category"><h3><span>${escapeHtml(category)}</span><small>${categoryServices.length}</small></h3><div>${categoryServices.map(service => `<label class="booking-service-choice"><input type="checkbox" name="serviceIds" value="${escapeHtml(service.id)}" ${selectedIds.has(String(service.id)) ? 'checked' : ''}><span><strong>${escapeHtml(service.name)}</strong><small>${escapeHtml(servicePrice(service))}</small></span></label>`).join('')}</div></section>`).join('');
    $('#booking-error').textContent = '';
    $('#booking-dialog').showModal();
  }

  async function saveBooking(event) {
    event.preventDefault();
    const form = event.target;
    const serviceIds = [...form.querySelectorAll('input[name="serviceIds"]:checked')].map(input => input.value);
    if (!serviceIds.length) { $('#booking-error').textContent = 'Select at least one service.'; return; }
    const payload = { action: 'update_booking_details', id: form.elements.id.value, name: form.elements.name.value.trim(), phone: form.elements.phone.value.trim(), email: form.elements.email.value.trim(), date: form.elements.date.value, time: form.elements.time.value, serviceIds, finalTotal: form.elements.finalTotal.value, note: form.elements.note.value.trim() };
    try {
      await api('update_booking_details', { method: 'POST', body: JSON.stringify(payload) });
      $('#booking-dialog').close();
      toast('Appointment saved');
      loadBookings();
    } catch (error) { $('#booking-error').textContent = error.message; }
  }

  async function deleteBooking(id) {
    if (!await confirmAction('Delete appointment?', 'This appointment will be permanently deleted.')) return;
    try {
      await api('delete_booking', { method: 'POST', body: JSON.stringify({ action: 'delete_booking', id }) });
      toast('Appointment deleted');
      loadBookings();
    } catch (error) { toast(error.message, 'error'); }
  }

  async function loadServices() {
    try {
      const data = await api('admin_services');
      services = data.services || [];
      if ($('#service-table')) renderServices();
    } catch (error) { toast(error.message, 'error'); }
  }

  function renderServices() {
    const body = $('#service-table');
    body.innerHTML = services.map(service => `<tr><td><strong>${escapeHtml(service.name)}</strong></td><td>${escapeHtml(service.category)}</td><td>${escapeHtml(service.priceLabel || `$${service.price}+`)}</td><td>${Number(service.duration)} min</td><td><label class="service-switch"><input class="toggle-service" type="checkbox" data-id="${escapeHtml(service.id)}" ${service.active === false ? '' : 'checked'}><span aria-hidden="true"></span><b>${service.active === false ? 'Hidden' : 'Active'}</b></label></td><td class="table-actions"><button class="edit-service" data-id="${escapeHtml(service.id)}">Edit</button><button class="delete-service" data-id="${escapeHtml(service.id)}">Delete</button></td></tr>`).join('');
    document.querySelectorAll('.toggle-service').forEach(input => input.onchange = () => toggleService(input));
    document.querySelectorAll('.edit-service').forEach(button => button.onclick = () => openService(button.dataset.id));
    document.querySelectorAll('.delete-service').forEach(button => button.onclick = () => removeService(button.dataset.id));
    $('#service-category').innerHTML = '<option value="">Choose a category</option>' + categories.map(category => `<option value="${escapeHtml(category)}">${escapeHtml(category)}</option>`).join('');
  }

  async function toggleService(input) {
    const active = input.checked;
    input.disabled = true;
    try {
      await api('toggle_service', { method: 'POST', body: JSON.stringify({ action: 'toggle_service', id: input.dataset.id, active }) });
      const service = services.find(item => String(item.id) === String(input.dataset.id));
      if (service) service.active = active;
      input.closest('.service-switch').querySelector('b').textContent = active ? 'Active' : 'Hidden';
      toast(active ? 'Service is visible online' : 'Service hidden from online booking');
    } catch (error) {
      input.checked = !active;
      toast(error.message, 'error');
    } finally { input.disabled = false; }
  }

  async function loadCategories() {
    try {
      const data = await api('admin_categories');
      categories = data.categories || [];
    } catch (error) { toast(error.message, 'error'); }
  }

  function renderCategoryEditor(name = '') {
    const form = $('#category-form');
    const select = $('#category-existing');
    select.innerHTML = '<option value="">Create new category</option>' + categories.map(category => `<option value="${escapeHtml(category)}">${escapeHtml(category)}</option>`).join('');
    select.value = name;
    form.elements.name.value = name;
    $('#category-dialog-title').textContent = name ? 'Edit category' : 'Add category';
    $('#category-service-options').innerHTML = services.length ? services.map(service => {
      const belongsHere = name !== '' && service.category === name;
      const detail = belongsHere ? 'Already in this category' : `Currently: ${service.category}`;
      return `<label class="category-service-choice ${belongsHere ? 'current' : ''}"><input type="checkbox" name="serviceIds" value="${escapeHtml(service.id)}" ${belongsHere ? 'checked disabled' : ''}><span><strong>${escapeHtml(service.name)}</strong><small>${escapeHtml(detail)}</small></span></label>`;
    }).join('') : '<p class="category-empty-services">No services have been created yet.</p>';
    const count = services.filter(service => service.category === name).length;
    const deleteButton = $('#category-delete-button');
    deleteButton.hidden = name === '';
    deleteButton.disabled = count > 0 || categories.length <= 1;
    deleteButton.title = count > 0 ? 'Move the services to another category first' : (categories.length <= 1 ? 'At least one category is required' : '');
    deleteButton.textContent = count > 0 ? `Delete category (${count} services)` : 'Delete category';
  }

  function openCategory(name = '') {
    const form = $('#category-form');
    form.reset();
    renderCategoryEditor(name);
    $('#category-error').textContent = '';
    $('#category-dialog').showModal();
    if (!name) form.elements.name.focus();
  }

  async function saveCategory(event) {
    event.preventDefault();
    const form = event.target;
    const serviceIds = [...form.querySelectorAll('input[name="serviceIds"]:checked:not(:disabled)')].map(input => input.value);
    try {
      await api('save_category', { method: 'POST', body: JSON.stringify({ action: 'save_category', oldName: form.elements.oldName.value, name: form.elements.name.value.trim(), serviceIds }) });
      $('#category-dialog').close();
      toast('Category saved');
      await loadCategories();
      await loadServices();
    } catch (error) { $('#category-error').textContent = error.message; }
  }

  async function removeCategory(name) {
    if (!await confirmAction('Delete category?', `Delete “${name}”?`)) return;
    try {
      await api('delete_category', { method: 'POST', body: JSON.stringify({ action: 'delete_category', name }) });
      $('#category-dialog').close();
      toast('Category deleted');
      await loadCategories();
      await loadServices();
    } catch (error) { toast(error.message, 'error'); }
  }

  function openService(id = '') {
    const form = $('#service-form');
    form.reset();
    form.elements.active.checked = true;
    $('#service-error').textContent = '';
    if (id) {
      const service = services.find(item => String(item.id) === id);
      Object.entries(service).forEach(([key, value]) => {
        if (form.elements[key]) form.elements[key].type === 'checkbox' ? form.elements[key].checked = value : form.elements[key].value = value ?? '';
      });
      $('#dialog-title').textContent = 'Edit service';
    } else {
      $('#dialog-title').textContent = 'Add service';
      form.elements.id.value = '';
    }
    $('#service-dialog').showModal();
  }

  async function saveService(event) {
    event.preventDefault();
    const form = event.target;
    const payload = { action: 'save_service', id: form.elements.id.value, name: form.elements.name.value.trim(), category: form.elements.category.value.trim(), description: form.elements.description.value.trim(), price: Number(form.elements.price.value), priceLabel: form.elements.priceLabel.value.trim(), duration: Number(form.elements.duration.value), active: form.elements.active.checked };
    try {
      await api('save_service', { method: 'POST', body: JSON.stringify(payload) });
      $('#service-dialog').close();
      toast('Service saved');
      loadServices();
    } catch (error) { $('#service-error').textContent = error.message; }
  }

  async function removeService(id) {
    if (!await confirmAction('Delete service?', 'This service will be removed from the booking menu.')) return;
    try {
      await api('delete_service', { method: 'POST', body: JSON.stringify({ action: 'delete_service', id }) });
      toast('Service deleted');
      loadServices();
    } catch (error) { toast(error.message, 'error'); }
  }

  function renderHours(hours) {
    $('#hours-list').innerHTML = WEEKDAYS.map((day, index) => {
      const entry = hours?.[String(index)] || { open: index !== 0, start: '10:00', end: index === 6 ? '18:00' : '19:00' };
      return `<div class="hours-row ${entry.open ? '' : 'closed'}" data-day="${index}"><label class="hours-day"><input name="dayOpen${index}" type="checkbox" ${entry.open ? 'checked' : ''}><span>${day}</span></label><div class="hours-times"><label>Open<input name="dayStart${index}" type="time" step="1800" value="${escapeHtml(entry.start)}" ${entry.open ? '' : 'disabled'}></label><span>to</span><label>Close<input name="dayEnd${index}" type="time" step="1800" value="${escapeHtml(entry.end)}" ${entry.open ? '' : 'disabled'}></label></div><strong>${entry.open ? 'Open' : 'Closed'}</strong></div>`;
    }).join('');
    document.querySelectorAll('.hours-day input').forEach(input => input.addEventListener('change', () => {
      const row = input.closest('.hours-row');
      row.classList.toggle('closed', !input.checked);
      row.querySelectorAll('.hours-times input').forEach(field => field.disabled = !input.checked);
      row.querySelector(':scope > strong').textContent = input.checked ? 'Open' : 'Closed';
    }));
  }

  function renderSpecialClosures() {
    const list = $('#special-closures-list');
    if (!list) return;
    list.innerHTML = specialClosures.length ? specialClosures.map((closure, index) => `<div class="closure-row"><div><strong>${escapeHtml(new Intl.DateTimeFormat('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' }).format(new Date(`${closure.date}T12:00:00`)))}</strong><span>${escapeHtml(closure.note || 'Special closure')}</span></div><button type="button" data-index="${index}" aria-label="Remove closed date">Remove</button></div>`).join('') : '<p class="closure-empty">No special closed dates have been added.</p>';
    list.querySelectorAll('button').forEach(button => button.onclick = () => { specialClosures.splice(Number(button.dataset.index), 1); renderSpecialClosures(); });
  }

  async function addSpecialClosure() {
    const date = $('#closure-date')?.value;
    const note = $('#closure-note')?.value.trim() || '';
    if (!date) { $('#closure-error').textContent = 'Choose a date to close.'; return; }
    if (specialClosures.some(item => item.date === date)) { $('#closure-error').textContent = 'This date is already closed.'; return; }
    try {
      const impact = await api('closure_impact', { query: `&date=${encodeURIComponent(date)}` });
      if (impact.activeBookings > 0) {
        const message = `${formatBookingDate(date)} currently has ${impact.activeBookings} active appointment${impact.activeBookings === 1 ? '' : 's'}. Closing this date only blocks new bookings. Please review and call these customers.`;
        const accepted = window.Swal ? (await window.Swal.fire({ icon: 'warning', title: 'Appointments already exist', text: message, showCancelButton: true, confirmButtonText: 'Close date anyway', cancelButtonText: 'Cancel', confirmButtonColor: '#aa7d3e' })).isConfirmed : confirm(message);
        if (!accepted) return;
      }
      specialClosures.push({ date, note });
      specialClosures.sort((a, b) => a.date.localeCompare(b.date));
      $('#closure-date').value = '';
      $('#closure-note').value = '';
      $('#closure-error').textContent = impact.activeBookings ? `${impact.activeBookings} existing appointment${impact.activeBookings === 1 ? '' : 's'} must be reviewed and contacted.` : '';
      toast('Closed date added — press Save settings to apply it', 'info');
      renderSpecialClosures();
    } catch (error) { $('#closure-error').textContent = error.message; }
  }

  async function loadSettings() {
    try {
      const data = await api('admin_settings');
      const form = $('#settings-form');
      applyAdminBranding(data.settings);
      form.elements.businessName.value = data.settings.businessName || '';
      form.elements.phone.value = data.settings.phone || '';
      form.elements.address.value = data.settings.address || '';
      form.elements.mapUrl.value = data.settings.mapUrl || '';
      renderHours(data.settings.hours || {});
      specialClosures = Array.isArray(data.settings.specialClosures) ? data.settings.specialClosures : [];
      renderSpecialClosures();
    } catch (error) { toast(error.message, 'error'); }
  }

  async function saveSettings(event) {
    event.preventDefault();
    const form = event.target;
    const hours = {};
    WEEKDAYS.forEach((_, index) => { hours[String(index)] = { open: form.elements[`dayOpen${index}`].checked, start: form.elements[`dayStart${index}`].value, end: form.elements[`dayEnd${index}`].value }; });
    const payload = { action: 'save_settings', businessName: form.elements.businessName.value.trim(), phone: form.elements.phone.value.trim(), address: form.elements.address.value.trim(), mapUrl: form.elements.mapUrl.value.trim(), hours, specialClosures };
    $('#settings-error').textContent = '';
    try {
      await api('save_settings', { method: 'POST', body: JSON.stringify(payload) });
      const logo = form.elements.logo.files[0];
      if (logo) {
        const upload = new FormData();
        upload.append('logo', logo);
        const response = await fetch(`${API}?action=upload_logo`, { method: 'POST', headers: { 'X-Admin-Token': token }, body: upload });
        const data = await response.json().catch(() => ({}));
        if (response.status === 401) { logout(false); throw new Error('Session expired.'); }
        if (!response.ok) throw new Error(data.message || 'Unable to upload the logo.');
        applyAdminBranding({ logoUrl: data.logoUrl });
        form.elements.logo.value = '';
      }
      toast('Settings saved');
    } catch (error) { $('#settings-error').textContent = error.message; }
  }

  const formatBytes = bytes => {
    const value = Number(bytes || 0);
    if (value < 1024) return `${value} B`;
    if (value < 1024 * 1024) return `${(value / 1024).toFixed(1)} KB`;
    if (value < 1024 * 1024 * 1024) return `${(value / 1024 / 1024).toFixed(2)} MB`;
    return `${(value / 1024 / 1024 / 1024).toFixed(2)} GB`;
  };

  async function loadDataStatus() {
    const wrap = $('#data-status-content');
    if (!wrap) return;
    try {
      const data = await api('data_status');
      const storage = data.bookingStorage;
      $('#data-state').textContent = data.empty ? 'Empty' : 'Contains data';
      $('#data-state').className = `data-state ${data.empty ? 'empty' : 'ready'}`;
      $('#data-bookings').textContent = String(data.bookingCount);
      $('#data-active-bookings').textContent = String(data.activeBookingCount);
      $('#data-services').textContent = `${data.activeServiceCount} / ${data.serviceCount}`;
      $('#data-size').textContent = formatBytes(data.dataBytes);
      $('#booking-storage-percent').textContent = `${Number(storage.usedPercent).toFixed(2)}%`;
      const storageName = storage.mode === 'mysql' ? 'MySQL booking database' : 'JSON booking file';
      $('#booking-storage-detail').textContent = `${storageName}: ${formatBytes(storage.bytes)} used of the configured ${formatBytes(storage.limitBytes)} safe operating capacity.`;
      const bar = $('#booking-storage-progress');
      bar.style.width = `${Math.min(100, Number(storage.usedPercent))}%`;
      const card = $('#booking-storage-card');
      card.classList.remove('healthy', 'warning', 'critical');
      card.classList.add(storage.state);
      renderDataHealthNotice(storage);
      $('#data-files').innerHTML = data.files.map(file => `<tr><td><strong>${escapeHtml(file.label)}</strong></td><td><span class="data-file-state ${file.exists ? 'ready' : 'missing'}">${file.exists ? 'Available' : 'Missing'}</span></td><td>${file.records}</td><td>${formatBytes(file.bytes)}</td><td>${file.updatedAt ? escapeHtml(salonDateTime(new Date(file.updatedAt), { dateStyle: 'medium', timeStyle: 'short' })) : '—'}</td></tr>`).join('');
      $('#data-updated').textContent = `Checked ${salonDateTime(salonNow(), { hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short' })}`;
    } catch (error) { wrap.innerHTML = `<p class="empty">${escapeHtml(error.message)}</p>`; }
  }

  function cleanupFilters() {
    const form = $('#cleanup-form');
    if (!form) return null;
    const from = form.elements.from.value;
    const to = form.elements.to.value;
    const statuses = [...form.querySelectorAll('input[name="statuses"]:checked')].map(input => input.value);
    if (!from || !to || from > to) throw new Error('Choose a valid start and end date.');
    if (!statuses.length) throw new Error('Select at least one booking status.');
    return { from, to, statuses };
  }

  function invalidateCleanupPreview() {
    cleanupPreview = null;
    if ($('#cleanup-delete')) $('#cleanup-delete').disabled = true;
    if ($('#cleanup-export')) $('#cleanup-export').disabled = true;
    if ($('#cleanup-total')) $('#cleanup-total').textContent = '—';
    if ($('#cleanup-range')) $('#cleanup-range').textContent = 'Filters changed — preview again before deleting';
  }

  function renderCleanupPreview(preview) {
    cleanupPreview = preview;
    $('#cleanup-total').textContent = String(preview.total);
    $('#cleanup-range').textContent = `${preview.from} through ${preview.to}`;
    ['pending', 'confirmed', 'completed', 'cancelled'].forEach(status => { $(`#cleanup-${status}`).textContent = String(preview.byStatus?.[status] || 0); });
    $('#cleanup-delete').disabled = preview.total < 1;
    $('#cleanup-export').disabled = preview.total < 1;
  }

  const cleanupPreviewMatches = filters => cleanupPreview && cleanupPreview.from === filters.from && cleanupPreview.to === filters.to && cleanupPreview.statuses.slice().sort().join(',') === filters.statuses.slice().sort().join(',');

  async function loadCleanupPreview(event) {
    event?.preventDefault();
    const error = $('#cleanup-error');
    if (!error) return;
    error.textContent = '';
    try {
      const filters = cleanupFilters();
      const query = `&from=${encodeURIComponent(filters.from)}&to=${encodeURIComponent(filters.to)}&statuses=${encodeURIComponent(filters.statuses.join(','))}`;
      const data = await api('bulk_delete_preview', { query });
      renderCleanupPreview(data.preview);
    } catch (problem) {
      invalidateCleanupPreview();
      error.textContent = problem.message;
    }
  }

  async function loadCleanupPage() {
    const data = await api('booking_date_bounds');
    cleanupBounds = { ...data.bounds, today: data.today };
    const help = $('#cleanup-preset-help');
    if (help) help.textContent = cleanupBounds.total ? `${cleanupBounds.total} booking records range from ${cleanupBounds.minDate} through ${cleanupBounds.maxDate}. “Older than” ranges never include future appointments.` : 'There are no booking records yet.';
    setCleanupPreset('all');
  }

  function setCleanupPreset(preset, preview = true) {
    const form = $('#cleanup-form');
    if (!form) return;
    const todayValue = cleanupBounds?.today || localDate(salonDate());
    if (preset === 'all') {
      form.elements.from.value = cleanupBounds?.minDate || todayValue;
      form.elements.to.value = cleanupBounds?.maxDate || todayValue;
    } else {
      const cutoff = dateValue(todayValue);
      const targetDay = cutoff.getDate();
      cutoff.setDate(1);
      cutoff.setMonth(cutoff.getMonth() - Number(preset));
      const lastTargetDay = new Date(cutoff.getFullYear(), cutoff.getMonth() + 1, 0).getDate();
      cutoff.setDate(Math.min(targetDay, lastTargetDay));
      const cutoffValue = localDate(cutoff);
      form.elements.from.value = cleanupBounds?.minDate && cleanupBounds.minDate <= cutoffValue ? cleanupBounds.minDate : cutoffValue;
      form.elements.to.value = cutoffValue;
    }
    document.querySelectorAll('[data-cleanup-preset]').forEach(button => button.classList.toggle('active', button.dataset.cleanupPreset === String(preset)));
    updateCleanupRangeTrigger();
    invalidateCleanupPreview();
    if (preview) loadCleanupPreview();
  }

  async function deleteCleanupBookings() {
    const error = $('#cleanup-error');
    error.textContent = '';
    try {
      const filters = cleanupFilters();
      if (!cleanupPreviewMatches(filters)) throw new Error('Preview the current filters before deleting.');
      if (cleanupPreview.total < 1) throw new Error('No matching bookings to delete.');
      let confirmed = false;
      if (window.Swal) {
        const result = await window.Swal.fire({ icon: 'warning', title: `Delete ${cleanupPreview.total} booking${cleanupPreview.total === 1 ? '' : 's'}?`, html: `<p>This permanently deletes records dated <strong>${escapeHtml(filters.from)}</strong> through <strong>${escapeHtml(filters.to)}</strong>.</p>`, input: 'text', inputLabel: 'Type DELETE to confirm', inputPlaceholder: 'DELETE', showCancelButton: true, confirmButtonText: 'Delete permanently', confirmButtonColor: '#a13d34', preConfirm: value => { if (value !== 'DELETE') { window.Swal.showValidationMessage('Type DELETE exactly to continue.'); return false; } return true; } });
        confirmed = result.isConfirmed;
      } else confirmed = prompt(`Type DELETE to permanently remove ${cleanupPreview.total} bookings.`) === 'DELETE';
      if (!confirmed) return;
      const button = $('#cleanup-delete');
      button.disabled = true;
      const data = await api('bulk_delete_bookings', { method: 'POST', body: JSON.stringify({ action: 'bulk_delete_bookings', ...filters, expectedCount: cleanupPreview.total, confirmation: 'DELETE' }) });
      toast(`${data.deleted} booking${data.deleted === 1 ? '' : 's'} deleted`);
      await loadCleanupPreview();
    } catch (problem) { invalidateCleanupPreview(); error.textContent = problem.message; }
  }

  async function exportCleanupCsv() {
    const error = $('#cleanup-error');
    error.textContent = '';
    const button = $('#cleanup-export');
    try {
      const filters = cleanupFilters();
      if (!cleanupPreviewMatches(filters)) throw new Error('Preview the current filters before downloading.');
      if (cleanupPreview.total < 1) throw new Error('No matching bookings to download.');
      button.disabled = true;
      button.textContent = 'Preparing CSV…';
      const response = await fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Admin-Token': token }, body: JSON.stringify({ action: 'export_bookings_csv', ...filters }) });
      if (response.status === 401) { logout(false); throw new Error('Session expired.'); }
      if (!response.ok) { const data = await response.json().catch(() => ({})); throw new Error(data.message || 'Unable to download the CSV file.'); }
      const blob = await response.blob();
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = `nail-studio-bookings-${filters.from}-to-${filters.to}.csv`;
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      toast(`${cleanupPreview.total} booking${cleanupPreview.total === 1 ? '' : 's'} exported`);
    } catch (problem) { error.textContent = problem.message; }
    finally { button.textContent = 'Download CSV'; button.disabled = !cleanupPreview || cleanupPreview.total < 1; }
  }

  function setAdminMenu(open) {
    const toggle = $('.admin-menu-toggle');
    const sidebar = toggle?.closest('aside');
    if (!toggle || !sidebar) return;
    sidebar.classList.toggle('menu-open', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Close admin menu' : 'Open admin menu');
  }

  $('#login-form')?.addEventListener('submit', login);
  if ($('#logout')) $('#logout').onclick = () => logout();
  if ($('.admin-menu-toggle')) $('.admin-menu-toggle').onclick = event => { event.stopPropagation(); setAdminMenu(!event.currentTarget.closest('aside').classList.contains('menu-open')); };
  document.addEventListener('click', event => { const sidebar = $('.admin-menu-toggle')?.closest('aside'); if (sidebar?.classList.contains('menu-open') && !sidebar.contains(event.target)) setAdminMenu(false); });
  document.addEventListener('keydown', event => { if (event.key === 'Escape') setAdminMenu(false); });
  if ($('#admin-period')) $('#admin-period').onchange = event => changePeriod(event.target.value);
  if ($('#calendar-status-filter')) $('#calendar-status-filter').onchange = event => { statusFilter = event.target.value; event.target.dataset.status = event.target.value; applyBookingFilter(); };
  if ($('#booking-search')) $('#booking-search').addEventListener('input', event => { searchFilter = event.target.value.trim(); $('#clear-booking-search').hidden = !searchFilter; clearTimeout(searchTimer); searchTimer = setTimeout(loadBookings, 300); });
  if ($('#clear-booking-search')) $('#clear-booking-search').onclick = () => { const input = $('#booking-search'); input.value = ''; searchFilter = ''; $('#clear-booking-search').hidden = true; clearTimeout(searchTimer); loadBookings(); input.focus(); };
  if ($('#admin-date')) {
    $('#admin-date').onchange = event => setDate(dateValue(event.target.value));
    $('#admin-date').addEventListener('click', event => {
      if (periodMode === 'week' || periodMode === 'custom') {
        event.preventDefault();
        openRangePicker({ anchor: event.currentTarget, startInput: $('#admin-date'), endInput: $('#admin-end-date'), mode: periodMode, context: 'calendar' });
      } else openPeriodPicker(event);
    });
    $('#admin-date').addEventListener('keydown', event => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        if (periodMode === 'week' || periodMode === 'custom') openRangePicker({ anchor: event.currentTarget, startInput: $('#admin-date'), endInput: $('#admin-end-date'), mode: periodMode, context: 'calendar' });
        else openPeriodPicker(event);
      }
    });
  }
  if ($('#admin-end-date')) {
    $('#admin-end-date').onchange = event => {
      if (event.target.value < currentDate) {
        event.target.value = currentDate;
        toast('End date cannot be before start date.', 'warning');
      }
      currentEndDate = event.target.value;
      loadBookings();
    };
    $('#admin-end-date').addEventListener('click', event => {
      if (periodMode === 'week' || periodMode === 'custom') {
        event.preventDefault();
        openRangePicker({ anchor: event.currentTarget, startInput: $('#admin-date'), endInput: $('#admin-end-date'), mode: periodMode, context: 'calendar', phase: periodMode === 'custom' ? 'end' : 'start' });
      }
    });
    $('#admin-end-date').addEventListener('keydown', event => {
      if ((event.key === 'Enter' || event.key === ' ') && (periodMode === 'week' || periodMode === 'custom')) {
        event.preventDefault();
        openRangePicker({ anchor: event.currentTarget, startInput: $('#admin-date'), endInput: $('#admin-end-date'), mode: periodMode, context: 'calendar', phase: periodMode === 'custom' ? 'end' : 'start' });
      }
    });
  }
  if ($('#admin-date-range-trigger')) $('#admin-date-range-trigger').onclick = event => openRangePicker({ anchor: event.currentTarget, startInput: $('#admin-date'), endInput: $('#admin-end-date'), mode: periodMode, context: 'calendar' });
  if ($('#prev-day')) $('#prev-day').onclick = () => shiftPeriod(-1);
  if ($('#next-day')) $('#next-day').onclick = () => shiftPeriod(1);
  if ($('#refresh-calendar')) $('#refresh-calendar').onclick = () => pollBookingsVersion(true);
  if ($('#refresh-data')) $('#refresh-data').onclick = loadDataStatus;
  $('#cleanup-form')?.addEventListener('submit', loadCleanupPreview);
  $('#cleanup-delete')?.addEventListener('click', deleteCleanupBookings);
  $('#cleanup-export')?.addEventListener('click', exportCleanupCsv);
  document.querySelectorAll('[data-cleanup-preset]').forEach(button => button.addEventListener('click', () => setCleanupPreset(button.dataset.cleanupPreset)));
  $('#cleanup-form')?.addEventListener('change', event => { if (event.target.name === 'from' || event.target.name === 'to') document.querySelectorAll('[data-cleanup-preset]').forEach(button => button.classList.remove('active')); invalidateCleanupPreview(); clearTimeout(cleanupRefreshTimer); cleanupRefreshTimer = setTimeout(loadCleanupPreview, 250); });
  document.querySelectorAll('#cleanup-form input[type="date"]').forEach(input => {
    input.addEventListener('click', event => {
      event.preventDefault();
      const form = event.currentTarget.form;
      openRangePicker({ anchor: event.currentTarget, startInput: form.elements.from, endInput: form.elements.to, mode: 'custom', context: 'cleanup', phase: event.currentTarget.name === 'to' && form.elements.from.value ? 'end' : 'start' });
    });
    input.addEventListener('keydown', event => {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        const form = event.currentTarget.form;
        openRangePicker({ anchor: event.currentTarget, startInput: form.elements.from, endInput: form.elements.to, mode: 'custom', context: 'cleanup', phase: event.currentTarget.name === 'to' && form.elements.from.value ? 'end' : 'start' });
      }
    });
  });
  if ($('#cleanup-date-range-trigger')) $('#cleanup-date-range-trigger').onclick = event => { const form=$('#cleanup-form'); openRangePicker({ anchor:event.currentTarget,startInput:form.elements.from,endInput:form.elements.to,mode:'custom',context:'cleanup' }); };
  document.addEventListener('click', event => {
    if (!rangePicker) return;
    const path = event.composedPath();
    if (!path.includes(rangePicker.element) && !path.includes(rangePicker.anchor) && event.target !== rangePicker.startInput && event.target !== rangePicker.endInput) closeRangePicker();
  });
  document.addEventListener('keydown', event => { if (event.key === 'Escape') closeRangePicker(); });
  window.addEventListener('resize', positionRangePicker);
  window.addEventListener('scroll', positionRangePicker, true);
  if ($('#add-service')) $('#add-service').onclick = () => openService();
  if ($('#add-category')) $('#add-category').onclick = () => openCategory();
  if ($('#category-existing')) $('#category-existing').onchange = event => { renderCategoryEditor(event.target.value); $('#category-error').textContent = ''; };
  if ($('#category-delete-button')) $('#category-delete-button').onclick = () => removeCategory($('#category-existing').value);
  document.querySelectorAll('.dialog-close').forEach(button => button.onclick = () => button.closest('dialog').close());
  $('#booking-form')?.addEventListener('submit', saveBooking);
  $('#service-form')?.addEventListener('submit', saveService);
  $('#category-form')?.addEventListener('submit', saveCategory);
  $('#settings-form')?.addEventListener('submit', saveSettings);
  if ($('#add-special-closure')) $('#add-special-closure').onclick = addSpecialClosure;
  if ($('#logo-file')) $('#logo-file').onchange = event => {
    const file = event.target.files[0];
    if (!file) return;
    if (!['image/png', 'image/jpeg', 'image/webp'].includes(file.type) || file.size > 3 * 1024 * 1024) {
      event.target.value = '';
      $('#settings-error').textContent = 'Choose a PNG, JPG or WebP image smaller than 3 MB.';
      return;
    }
    $('#settings-error').textContent = '';
    $('#logo-preview').src = URL.createObjectURL(file);
  };
  setInterval(updateSalonClock, 60000);

  loadPublicBranding();
  if (token) showAdmin();
  if (PAGE === 'calendar') {
    setInterval(() => pollBookingsVersion(false), 45000);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') pollBookingsVersion(false); });
    window.addEventListener('focus', () => pollBookingsVersion(false));
  }
})();
