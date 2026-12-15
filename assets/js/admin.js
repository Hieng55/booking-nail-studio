(() => {
  'use strict';

  const API = 'api.php';
  const PAGE = document.body.dataset.adminPage || 'calendar';
  const $ = selector => document.querySelector(selector);
  const escapeHtml = value => String(value ?? '').replace(/[&<>'"]/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' }[character]));
  const localDate = date => [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');

  let token = sessionStorage.getItem('royal_admin') || '';
  let services = [];
  let currentBookings = [];
  let currentDate = '';
  let currentEndDate = '';
  let periodMode = $('#admin-period')?.value || 'day';
  let statusFilter = 'all';
  let serviceFilter = 'all';
  let searchTerm = '';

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
      throw new Error('The server is unavailable. Please check the cPanel PHP setup.');
    }
    if (response.status === 401) {
      logout(false);
      throw new Error('Session expired.');
    }
    if (!response.ok) throw new Error(data.message || 'The request could not be completed.');
    return data;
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
        throw new Error('The server is unavailable. Please check the cPanel PHP setup.');
      }
      if (!response.ok) throw new Error(data.message || 'Incorrect password');
      token = data.token;
      sessionStorage.setItem('royal_admin', token);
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
    $('#admin-shell')?.classList.remove('active');
    if ($('#login-screen')) $('#login-screen').style.display = 'grid';
  }

  async function showAdmin() {
    try {
      await api('verify');
      $('#login-screen').style.display = 'none';
      $('#admin-shell').classList.add('active');
      if (PAGE === 'services') await loadServices();
      if (PAGE === 'calendar' || PAGE === 'bookings') {
        setDate(new Date());
        if (PAGE === 'bookings') loadServices();
      }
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

  function setDate(date) {
    const dateInput = $('#admin-date');
    if (!dateInput) return;
    const endInput = $('#admin-end-date');
    const separator = $('#range-separator');
    const toolbar = $('#appointment-toolbar');
    const week = periodMode === 'week';
    const custom = periodMode === 'custom';
    const range = week || custom;
    const selected = week ? weekStart(date) : new Date(date);

    currentDate = periodMode === 'month' ? localDate(selected).slice(0, 7) : localDate(selected);
    dateInput.type = periodMode === 'month' ? 'month' : 'date';
    dateInput.value = currentDate;

    if (week) {
      const end = new Date(selected);
      end.setDate(end.getDate() + 6);
      currentEndDate = localDate(end);
      endInput.value = currentEndDate;
    } else if (custom) {
      if (!currentEndDate || currentEndDate < currentDate) {
        const end = new Date(selected);
        end.setDate(end.getDate() + 6);
        currentEndDate = localDate(end);
      }
      endInput.value = currentEndDate;
    } else {
      currentEndDate = '';
    }

    endInput.hidden = !range;
    endInput.readOnly = week;
    endInput.setAttribute('aria-label', week ? 'End of week' : 'End date');
    separator.hidden = !range;
    toolbar.classList.toggle('range-mode', range);
    $('#go-today').textContent = periodMode === 'month' ? 'This month' : week ? 'This week' : custom ? 'Next 7 days' : 'Today';
    loadBookings();
  }

  function changePeriod(mode) {
    const base = currentDate ? dateValue(currentDate) : new Date();
    periodMode = mode;
    if (mode === 'custom') currentEndDate = '';
    setDate(base);
  }

  function shiftPeriod(amount) {
    const base = dateValue(currentDate);
    if (periodMode === 'month') base.setMonth(base.getMonth() + amount);
    else if (periodMode === 'custom') {
      const end = dateValue(currentEndDate);
      const length = Math.max(1, Math.round((end - base) / 86400000) + 1);
      base.setDate(base.getDate() + amount * length);
      end.setDate(end.getDate() + amount * length);
      currentEndDate = localDate(end);
    } else base.setDate(base.getDate() + amount * (periodMode === 'week' ? 7 : 1));
    setDate(base);
  }

  function goToCurrentPeriod() {
    if (periodMode === 'custom') currentEndDate = '';
    setDate(new Date());
  }

  function openPeriodPicker(event) {
    const input = event.currentTarget;
    if (typeof input.showPicker === 'function') {
      try { input.showPicker(); } catch (_) { input.focus(); }
    } else input.focus();
  }

  function filteredBookings() {
    const query = searchTerm.toLowerCase();
    return currentBookings.filter(item => {
      if (statusFilter !== 'all' && item.status !== statusFilter) return false;
      if (serviceFilter !== 'all' && !(item.services || []).some(service => String(service.id) === serviceFilter)) return false;
      if (!query) return true;
      const haystack = [item.code, item.name, item.phone, item.email, item.note, ...(item.services || []).map(service => service.name)].join(' ').toLowerCase();
      return haystack.includes(query);
    });
  }

  function applyBookingFilter() {
    const items = PAGE === 'bookings'
      ? filteredBookings()
      : statusFilter === 'all' ? currentBookings : currentBookings.filter(item => item.status === statusFilter);
    renderBookings(items);
  }

  function updateCalendarStatusCounts() {
    document.querySelectorAll('#calendar-status-filter option').forEach(option => {
      const status = option.value;
      const count = status === 'all' ? currentBookings.length : currentBookings.filter(item => item.status === status).length;
      option.textContent = `${option.dataset.label} (${count})`;
    });
  }

  function renderServiceFilter() {
    const select = $('#admin-service-filter');
    if (!select) return;
    const selected = serviceFilter;
    select.innerHTML = '<option value="all">All services</option>' + services.map(service => `<option value="${escapeHtml(service.id)}">${escapeHtml(service.name)}</option>`).join('');
    select.value = services.some(service => String(service.id) === selected) ? selected : 'all';
    serviceFilter = select.value;
  }

  function exportBookings() {
    const items = filteredBookings();
    if (!items.length) {
      toast('No appointments to export.', 'warning');
      return;
    }
    const quote = value => {
      let cell = String(value ?? '');
      if (/^[\s]*[=+\-@]/.test(cell)) cell = `'${cell}`;
      return `"${cell.replace(/"/g, '""')}"`;
    };
    const headers = ['Date', 'Time', 'Code', 'Name', 'Phone', 'Email', 'Services', 'Status', 'Estimated total', 'Final total', 'Note'];
    const rows = items.slice().sort(sortBookings).map(item => [item.date, item.time, item.code, item.name, item.phone, item.email, (item.services || []).map(service => service.name).join(' | '), item.status, item.total ?? 'Contact us', item.finalTotal ?? '', item.note]);
    const csv = '\uFEFF' + [headers, ...rows].map(row => row.map(quote).join(',')).join('\r\n');
    const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = `appointments-${currentDate}${periodMode === 'week' || periodMode === 'custom' ? `-to-${currentEndDate}` : ''}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

  async function loadBookings() {
    if (!$('#appointments')) return;
    try {
      const query = periodMode === 'month' ? `&month=${currentDate}` : periodMode === 'week' || periodMode === 'custom' ? `&from=${currentDate}&to=${currentEndDate}` : `&date=${currentDate}`;
      const data = await api('bookings', { query });
      currentBookings = data.bookings || [];
      applyBookingFilter();
    } catch (error) {
      $('#appointments').innerHTML = `<p class="empty">${escapeHtml(error.message)}</p>`;
    }
  }

  const sortBookings = (first, second) => (first.date || '').localeCompare(second.date || '') || (first.time || '').localeCompare(second.time || '');

  function bookingCard(booking) {
    const status = String(booking.status || 'pending');
    const statusLabel = status[0].toUpperCase() + status.slice(1);
    const initial = String(booking.name || '?').trim().charAt(0).toUpperCase();
    const priceHint = booking.total === null || booking.total === undefined ? 'Enter price' : `Est. $${booking.total}`;
    const actions = PAGE === 'bookings' ? `<div class="appt-actions"><label class="status-control"><span>Status</span><select class="status-select" data-id="${escapeHtml(booking.id)}">${['pending', 'confirmed', 'completed', 'cancelled'].map(option => `<option value="${option}" ${option === status ? 'selected' : ''}>${option[0].toUpperCase() + option.slice(1)}</option>`).join('')}</select></label><label class="final-price-control"><span>Final price</span><input class="final-price-input" data-id="${escapeHtml(booking.id)}" type="number" min="0" step="0.01" value="${booking.finalTotal === null || booking.finalTotal === undefined ? '' : escapeHtml(booking.finalTotal)}" placeholder="${escapeHtml(priceHint)}"></label><button class="icon-button delete-booking" data-id="${escapeHtml(booking.id)}">Delete</button></div>` : '';
    return `<article class="appointment ${escapeHtml(status)}"><div class="appt-card-head"><div class="appt-time"><strong>${formatTime(booking.time)}</strong><small>#${escapeHtml(booking.code)}</small></div><span class="status-badge ${escapeHtml(status)}">${escapeHtml(statusLabel)}</span></div><div class="client"><span class="client-avatar">${escapeHtml(initial)}</span><div class="client-info"><strong>${escapeHtml(booking.name)}</strong>${booking.email ? `<a href="mailto:${escapeHtml(booking.email)}">${escapeHtml(booking.email)}</a>` : '<span>No email provided</span>'}<a href="tel:${escapeHtml(booking.phone)}">${escapeHtml(booking.phone)}</a></div></div><div class="appt-services"><small>Services</small><div class="service-tags">${(booking.services || []).map(service => `<span>${escapeHtml(service.name)}</span>`).join('')}</div>${booking.note ? `<p class="appt-note">“${escapeHtml(booking.note)}”</p>` : ''}</div>${actions}</article>`;
  }

  function formatBookingDate(value) {
    return new Intl.DateTimeFormat('en-US', { weekday: 'long', month: 'long', day: 'numeric' }).format(new Date(`${value}T12:00:00`));
  }

  function renderBookings(items) {
    const active = currentBookings.filter(item => item.status !== 'cancelled');
    const pending = currentBookings.filter(item => item.status === 'pending');
    const revenue = active.reduce((total, item) => total + Number(item.finalTotal ?? item.total ?? 0), 0);
    const sorted = items.slice().sort(sortBookings);

    if (PAGE === 'calendar') updateCalendarStatusCounts();

    if ($('#stat-count')) $('#stat-count').textContent = active.length;
    if ($('#stat-pending')) $('#stat-pending').textContent = pending.length;
    if ($('#stat-revenue')) $('#stat-revenue').textContent = `$${Math.round(revenue * 100) / 100}`;

    if (!sorted.length) {
      const statusText = statusFilter !== 'all' ? `${statusFilter} ` : '';
      const periodLabel = periodMode === 'custom' ? 'date range' : periodMode;
      $('#appointments').innerHTML = `<p class="empty">No ${statusText}appointments for this ${periodLabel}.</p>`;
    } else if (periodMode !== 'day') {
      const groups = sorted.reduce((all, item) => { if (!all[item.date]) all[item.date] = []; all[item.date].push(item); return all; }, {});
      $('#appointments').innerHTML = Object.entries(groups).map(([date, bookings]) => `<section class="appointment-day"><div class="appointment-date"><strong>${escapeHtml(formatBookingDate(date))}</strong><span>${bookings.length} appointment${bookings.length === 1 ? '' : 's'}</span></div><div class="appointment-list">${bookings.map(bookingCard).join('')}</div></section>`).join('');
    } else {
      $('#appointments').innerHTML = sorted.map(bookingCard).join('');
    }

    if (PAGE === 'bookings') {
      document.querySelectorAll('.status-select').forEach(element => element.addEventListener('change', () => updateBooking(element.dataset.id, element.value)));
      document.querySelectorAll('.final-price-input').forEach(element => element.addEventListener('change', () => updateBookingPrice(element.dataset.id, element.value)));
      document.querySelectorAll('.delete-booking').forEach(element => element.addEventListener('click', () => deleteBooking(element.dataset.id)));
    }
  }

  function formatTime(time) {
    const [hour, minute] = time.split(':').map(Number);
    return `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour >= 12 ? 'PM' : 'AM'}`;
  }

  async function updateBooking(id, status) {
    try {
      await api('update_booking', { method: 'POST', body: JSON.stringify({ action: 'update_booking', id, status }) });
      toast('Appointment updated');
      loadBookings();
    } catch (error) { toast(error.message, 'error'); }
  }

  async function updateBookingPrice(id, value) {
    try {
      await api('update_booking_price', { method: 'POST', body: JSON.stringify({ action: 'update_booking_price', id, finalTotal: value }) });
      toast(value === '' ? 'Final price cleared' : 'Final price saved');
      loadBookings();
    } catch (error) { toast(error.message, 'error'); }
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
      renderServiceFilter();
    } catch (error) { toast(error.message, 'error'); }
  }

  function renderServices() {
    const body = $('#service-table');
    body.innerHTML = services.map(service => `<tr><td><strong>${escapeHtml(service.name)}</strong></td><td>${escapeHtml(service.category)}</td><td>${escapeHtml(service.priceLabel || `$${service.price}+`)}</td><td>${Number(service.duration)} min</td><td><span class="tag ${service.active === false ? 'off' : ''}">${service.active === false ? 'Hidden' : 'Active'}</span></td><td class="table-actions"><button class="edit-service" data-id="${escapeHtml(service.id)}">Edit</button><button class="delete-service" data-id="${escapeHtml(service.id)}">Delete</button></td></tr>`).join('');
    document.querySelectorAll('.edit-service').forEach(button => button.onclick = () => openService(button.dataset.id));
    document.querySelectorAll('.delete-service').forEach(button => button.onclick = () => removeService(button.dataset.id));
    $('#categories').innerHTML = [...new Set(services.map(service => service.category))].map(category => `<option value="${escapeHtml(category)}">`).join('');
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
    const payload = { action: 'save_service', id: form.elements.id.value, name: form.elements.name.value.trim(), category: form.elements.category.value.trim(), price: Number(form.elements.price.value), priceLabel: form.elements.priceLabel.value.trim(), duration: Number(form.elements.duration.value), active: form.elements.active.checked };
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

  $('#login-form')?.addEventListener('submit', login);
  if ($('#logout')) $('#logout').onclick = () => logout();
  if ($('#admin-period')) $('#admin-period').onchange = event => changePeriod(event.target.value);
  if ($('#admin-status-filter')) $('#admin-status-filter').onchange = event => { statusFilter = event.target.value; applyBookingFilter(); };
  if ($('#calendar-status-filter')) $('#calendar-status-filter').onchange = event => { statusFilter = event.target.value; applyBookingFilter(); };
  if ($('#admin-service-filter')) $('#admin-service-filter').onchange = event => { serviceFilter = event.target.value; applyBookingFilter(); };
  if ($('#admin-search')) $('#admin-search').oninput = event => { searchTerm = event.target.value.trim(); applyBookingFilter(); };
  if ($('#export-bookings')) $('#export-bookings').onclick = exportBookings;
  if ($('#admin-date')) {
    $('#admin-date').onchange = event => setDate(dateValue(event.target.value));
    $('#admin-date').addEventListener('click', openPeriodPicker);
    $('#admin-date').addEventListener('keydown', event => {
      if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); openPeriodPicker(event); }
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
    $('#admin-end-date').addEventListener('click', event => { if (!event.currentTarget.readOnly) openPeriodPicker(event); });
    $('#admin-end-date').addEventListener('keydown', event => {
      if (!event.currentTarget.readOnly && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); openPeriodPicker(event); }
    });
  }
  if ($('#prev-day')) $('#prev-day').onclick = () => shiftPeriod(-1);
  if ($('#next-day')) $('#next-day').onclick = () => shiftPeriod(1);
  if ($('#go-today')) $('#go-today').onclick = goToCurrentPeriod;
  if ($('#add-service')) $('#add-service').onclick = () => openService();
  if ($('.dialog-close')) $('.dialog-close').onclick = () => $('#service-dialog').close();
  $('#service-form')?.addEventListener('submit', saveService);
  if ($('#today-label')) $('#today-label').textContent = new Intl.DateTimeFormat('en-US', { weekday: 'long', month: 'long', day: 'numeric' }).format(new Date());

  if (token) showAdmin();
})();
