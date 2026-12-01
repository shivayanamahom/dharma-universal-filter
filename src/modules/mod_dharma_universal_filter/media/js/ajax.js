/*
 * Dharma Universal Filter
 * Copyright (c) 2026 Dharma Design. GNU/GPL.
 */

const formSelector = 'form[data-dharma-filter-ajax]';
const productsSelector = '[radicalmart-ajax="products"],[data-radicalmart-ajax="products"]';
const checklistSelector = '[data-duf-vchecklist]';
const dropdownSelector = '[data-duf-checkselect]';
let activeRequest;
let historyEnabled = false;

function formUrl(form) {
  const url = new URL(form.action);
  for (const name of [...url.searchParams.keys()]) {
    if (name === 'tmpl' || name === 'limitstart' || name === 'start' || name.startsWith('filter[')) {
      url.searchParams.delete(name);
    }
  }

  const current = new URL(location.href);
  const currency = current.searchParams.get('filter[currency]');
  if (currency) url.searchParams.set('filter[currency]', currency);

  const positions = new Map();
  for (const [name, value] of new FormData(form)) {
    if (value === '') continue;
    if (name.endsWith('[]')) {
      const position = positions.get(name) || 0;
      positions.set(name, position + 1);
      url.searchParams.set(name.slice(0, -2) + '[' + position + ']', value);
    } else {
      url.searchParams.set(name, value);
    }
  }
  return url;
}

function closeOffcanvas(form) {
  form.closest('.duf-offcanvas')?.querySelector('[data-bs-dismiss="offcanvas"]')?.click();
}

function showChecklist(list, expanded) {
  const limit = Number(list.dataset.visibleCount);
  const toggle = list.querySelector('[data-duf-vchecklist-toggle]');
  if (!toggle || !limit) return;
  list.classList.toggle('is-expanded', expanded);
  let hiddenCount = 0;
  list.querySelectorAll('.form-check,.rm-color-swatches__option').forEach((item, index) => {
    const extra = index >= limit && !item.querySelector('input:checked');
    if (extra) hiddenCount++;
    const li = item.parentElement?.tagName === 'LI' ? item.parentElement : null;
    (li || item).hidden = !expanded && extra;
    if (li) item.hidden = false;
  });
  toggle.hidden = hiddenCount === 0;
  toggle.setAttribute('aria-expanded', String(expanded));
  toggle.querySelector('[data-duf-vchecklist-label]').textContent = expanded
    ? list.dataset.hideExtra : list.dataset.showAll;
}

function updateDropdown(root) {
  const count = root.querySelectorAll('input[type="checkbox"]:checked').length;
  const summary = root.querySelector('summary');
  summary.querySelector('.duf-checkselect__text').textContent = count ? root.dataset.label : root.dataset.empty;

  let badge = summary.querySelector('.duf-checkselect__count');
  let clear = summary.querySelector('[data-duf-checkselect-clear]');
  if (!count) {
    badge?.remove();
    clear?.remove();
    return;
  }
  if (!badge) {
    badge = document.createElement('span');
    badge.className = 'duf-checkselect__count';
    summary.append(badge);
  }
  badge.textContent = count;
  if (!clear) {
    clear = document.createElement('span');
    clear.className = 'duf-checkselect__clear';
    clear.setAttribute('role', 'button');
    clear.tabIndex = 0;
    clear.setAttribute('aria-label', root.dataset.reset);
    clear.setAttribute('data-duf-checkselect-clear', '');
    clear.textContent = '×';
    summary.append(clear);
  }
}

function replaceForm(form, incoming) {
  const previouslyShown = new Map([...form.querySelectorAll('.accordion-collapse[id]')]
    .map(section => [section.id, section.classList.contains('show')]));
  const listName = list => list.querySelector('input[name]')?.name;
  const expanded = new Set([...form.querySelectorAll(checklistSelector + '.is-expanded')].map(listName));

  form.replaceChildren(...incoming.childNodes);
  for (const section of form.querySelectorAll('.accordion-collapse[id]')) {
    if (!previouslyShown.has(section.id)) continue;
    const open = previouslyShown.get(section.id);
    section.classList.toggle('show', open);
    const header = form.querySelector('[aria-controls="' + CSS.escape(section.id) + '"]');
    header?.classList.toggle('collapsed', !open);
    header?.setAttribute('aria-expanded', String(open));
  }
  for (const list of form.querySelectorAll(checklistSelector)) {
    showChecklist(list, expanded.has(listName(list)));
  }
}

function applyResponse(fragment, responseUrl) {
  const contents = new DOMParser().parseFromString(fragment, 'text/html');
  if (!contents.querySelector(productsSelector)) throw new Error('Missing RadicalMart products');

  for (const link of contents.querySelectorAll('a[href]')) {
    try {
      const url = new URL(link.getAttribute('href'), responseUrl);
      if (url.origin !== location.origin || url.searchParams.get('tmpl') !== 'radicalmart_ajax') continue;
      url.searchParams.delete('tmpl');
      link.href = url.toString();
    } catch (e) {}
  }
  for (const form of document.querySelectorAll(formSelector)) {
    const incoming = contents.querySelector(formSelector
      + '[data-dharma-filter-ajax="' + CSS.escape(form.dataset.dharmaFilterAjax) + '"]');
    if (incoming) replaceForm(form, incoming);
  }
  for (const badge of document.querySelectorAll('[data-duf-badge]')) {
    const incoming = contents.querySelector('[data-duf-badge="' + CSS.escape(badge.dataset.dufBadge) + '"]');
    badge.textContent = incoming?.textContent ?? '';
    badge.hidden = !incoming || incoming.hidden;
  }
  for (const part of ['title', 'products', 'pagination']) {
    const selector = '[radicalmart-ajax="' + part + '"],[data-radicalmart-ajax="' + part + '"]';
    const incoming = contents.querySelector(selector);
    if (incoming) document.querySelector(selector)?.replaceChildren(...incoming.childNodes);
  }

  const title = contents.querySelector('#pageTitle')?.content;
  if (title) document.title = title;
  try {
    window.RadicalMartCart?.()?.loadActions(productsSelector);
  } catch (e) {}
  document.dispatchEvent(new CustomEvent('onDharmaUniversalFilterAfterAjax'));
}

async function updateCatalog(url, push) {
  activeRequest?.abort();
  const request = new AbortController();
  activeRequest = request;
  const loading = document.querySelector('[radicalmart-ajax="loading"],[data-radicalmart-ajax="loading"]');
  if (loading) loading.style.display = '';

  try {
    const fetchUrl = new URL(url);
    fetchUrl.searchParams.set('tmpl', 'radicalmart_ajax');
    const response = await fetch(fetchUrl, {
      signal: request.signal,
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    });
    if (!response.ok) throw new Error('RadicalMart HTTP ' + response.status);
    const fragment = await response.text();
    if (activeRequest !== request) return;

    applyResponse(fragment, response.url);
    const pageUrl = new URL(response.url);
    pageUrl.searchParams.delete('tmpl');
    if (push && pageUrl.href !== location.href) {
      history.pushState(null, '', pageUrl);
      historyEnabled = true;
    }
  } catch (error) {
    if (activeRequest === request && error.name !== 'AbortError') {
      if (push) location.assign(url);
      else location.reload();
    }
  } finally {
    if (activeRequest === request) {
      activeRequest = undefined;
      if (loading) loading.style.display = 'none';
    }
  }
}

function submitFilter(form) {
  const url = formUrl(form);
  if (form.dataset.dufAjax === '1' && document.querySelector(productsSelector)) {
    updateCatalog(url, true);
  } else {
    location.assign(url);
  }
}

function syncPrice(input, slider, commit) {
  const key = input.dataset.dufPrice;
  const values = ['from', 'to'].map(bound => slider.querySelector('[data-duf-price="' + bound + '"]:not([type="range"])'));
  const ranges = ['from', 'to'].map(bound => slider.querySelector('[data-duf-price="' + bound + '"][type="range"]'));
  const index = key === 'from' ? 0 : 1;
  const value = values[index];
  const range = ranges[index];
  const lower = index === 0 ? Number(range.min) : Number(ranges[0].value);
  const upper = index === 0 ? Number(ranges[1].value) : Number(range.max);
  const empty = input.type !== 'range' && input.value.trim() === '';
  const parsed = Number(input.value);
  if (!empty && Number.isNaN(parsed)) return;
  const bounded = empty ? (index === 0 ? lower : upper) : Math.min(upper, Math.max(lower, parsed));
  range.value = bounded;
  if (input.type === 'range' || commit) value.value = empty ? '' : bounded;
}

document.addEventListener('input', event => {
  const slider = event.target.closest?.('[data-dharma-price-slider]');
  if (slider && event.target.dataset.dufPrice) syncPrice(event.target, slider, false);
});

document.addEventListener('change', event => {
  const input = event.target;
  const form = input.closest?.(formSelector);
  if (!form) return;

  const slider = input.closest('[data-dharma-price-slider]');
  if (slider && input.dataset.dufPrice) syncPrice(input, slider, true);
  const dropdown = input.closest(dropdownSelector);
  if (dropdown) {
    updateDropdown(dropdown);
    if (dropdown.dataset.submitMode !== 'instant') return;
    submitFilter(form);
  } else if (form.dataset.dufAjax === '1' && form.dataset.dufAuto === '1') {
    submitFilter(form);
  }
});

document.addEventListener('toggle', event => {
  const current = event.target;
  if (!current.matches?.(dropdownSelector) || !current.open) return;
  for (const other of current.closest(formSelector)?.querySelectorAll(dropdownSelector + '[open]') || []) {
    if (other !== current) other.open = false;
  }
}, true);

function clearDropdown(clear) {
  const dropdown = clear.closest(dropdownSelector);
  for (const input of dropdown.querySelectorAll('input[type="checkbox"]:checked')) input.checked = false;
  updateDropdown(dropdown);
  if (dropdown.dataset.submitMode === 'instant') submitFilter(dropdown.closest(formSelector));
}

document.addEventListener('submit', event => {
  if (!event.target.matches(formSelector)) return;
  event.preventDefault();
  closeOffcanvas(event.target);
  submitFilter(event.target);
});

document.addEventListener('keydown', event => {
  const clear = event.target.closest?.('[data-duf-checkselect-clear]');
  if (!clear || (event.key !== 'Enter' && event.key !== ' ')) return;
  event.preventDefault();
  clearDropdown(clear);
});

document.addEventListener('click', event => {
  const target = event.target;
  if (!target.closest) return;
  const toggle = target.closest('[data-duf-vchecklist-toggle]');
  if (toggle) {
    const list = toggle.closest(checklistSelector);
    showChecklist(list, !list.classList.contains('is-expanded'));
    return;
  }

  const clear = target.closest('[data-duf-checkselect-clear]');
  if (clear) {
    event.preventDefault();
    clearDropdown(clear);
    return;
  }

  const apply = target.closest('[data-duf-checkselect-apply]');
  if (apply) {
    apply.closest(dropdownSelector).open = false;
    apply.closest(formSelector).requestSubmit();
    return;
  }

  if (!target.closest(dropdownSelector)) {
    for (const dropdown of document.querySelectorAll(dropdownSelector + '[open]')) dropdown.open = false;
  }

  const link = target.closest('a[href]');
  if (!link || event.defaultPrevented || event.button !== 0
    || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

  const reset = link.matches('[data-duf-reset]');
  const form = reset ? link.closest(formSelector) : document.querySelector(formSelector + '[data-duf-ajax="1"]');
  if (form?.dataset.dufAjax !== '1' || !document.querySelector(productsSelector)) return;
  if (!reset && !link.closest('[radicalmart-ajax="pagination"],[data-radicalmart-ajax="pagination"]')) return;
  try {
    const url = new URL(link.href);
    if ((url.protocol !== 'http:' && url.protocol !== 'https:') || url.origin !== location.origin) return;
    event.preventDefault();
    if (reset) closeOffcanvas(form);
    updateCatalog(url, true);
  } catch (e) {}
});

window.addEventListener('popstate', () => {
  if (historyEnabled && document.querySelector(productsSelector)) updateCatalog(new URL(location.href), false);
});

// Existing template overrides can continue calling this entry point.
window.DharmaUniversalFilter = {
  ajaxSubmit(event) {
    const form = event.target.closest?.(formSelector);
    if (!form) return;
    event.preventDefault();
    submitFilter(form);
  }
};

const stickyPositions = new Map();
function updateStickies(reset = false) {
  for (const element of document.querySelectorAll('[data-duf-sticky-top]')) {
    let placeholder = stickyPositions.get(element);
    if (!placeholder) {
      placeholder = document.createElement('div');
      element.before(placeholder);
      stickyPositions.set(element, placeholder);
    }
    if (reset || getComputedStyle(element).display === 'none') {
      element.classList.remove('duf-filter-sticky--fixed');
      element.style.removeProperty('left');
      element.style.removeProperty('width');
      placeholder.hidden = true;
    }
    if (getComputedStyle(element).display === 'none') continue;
    const anchor = placeholder.hidden ? element : placeholder;
    const rect = anchor.getBoundingClientRect();
    const fixed = rect.top < Number(element.dataset.dufStickyTop);
    element.classList.toggle('duf-filter-sticky--fixed', fixed);
    placeholder.hidden = !fixed;
    if (fixed) {
      placeholder.style.height = element.offsetHeight + 'px';
      placeholder.style.width = rect.width + 'px';
      element.style.left = rect.left + 'px';
      element.style.width = rect.width + 'px';
    } else {
      element.style.removeProperty('left');
      element.style.removeProperty('width');
    }
  }
}

for (const list of document.querySelectorAll(checklistSelector)) showChecklist(list, false);
if (document.querySelector('[data-duf-sticky-top]')) {
  window.addEventListener('scroll', () => updateStickies(), { passive: true });
  window.addEventListener('resize', () => updateStickies(true));
  updateStickies(true);
}
