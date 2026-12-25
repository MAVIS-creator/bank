'use strict';

// CampusCart — Live PHP REST API Frontend (Zero external dependencies, LAN/Offline ready)
const API_BASE = 'api/v1';

const state = {
  ready: false,
  csrfToken: '',
  user: null,
  products: [],
  productsPagination: { page: 1, limit: 20, total: 0, total_pages: 1 },
  categories: [],
  cart: { items: [], total_kobo: 0, item_count: 0, cart_revision: 1, is_valid: true, warnings: [] },
  wallet: null,
  walletTx: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
  walletTransfers: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
  walletTab: 'transfer',
  verifiedRecipient: null,
  transferRecipientInput: '',
  transferBusy: false,
  orders: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
  currentOrder: null,
  checkoutError: '',
  checkoutBusy: false,
  checkoutPin: '',
  idempotency: { revision: null, key: null },
  search: '',
  category: 'All',
  adminTab: 'inventory',
  adminEditingId: null,
  admin: {
    dashboard: null,
    products: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
    orders: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
    customers: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
    transactions: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
    auditLogs: { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } },
  },
};

const root = document.querySelector('#app');

const esc = (v) =>
  String(v ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
  }[c]));

const money = (kobo) => {
  const amount = Number(kobo || 0) / 100;
  try {
    return new Intl.NumberFormat('en-NG', {
      style: 'currency',
      currency: 'NGN',
      maximumFractionDigits: 2,
    }).format(amount);
  } catch {
    return '₦' + amount.toFixed(2);
  }
};

const formatDate = (iso) => {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return esc(iso);
  return d.toLocaleString(undefined, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
};

let toastTimer;
function toast(message) {
  const el = document.querySelector('#toast');
  if (!el) return;
  el.textContent = message;
  el.classList.add('visible');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => el.classList.remove('visible'), 3400);
}

function generateIdempotencyKey(prefix = 'chk_') {
  if (window.crypto && typeof window.crypto.randomUUID === 'function') {
    return prefix + window.crypto.randomUUID();
  }
  return prefix + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 12);
}

function getCheckoutIdempotencyKey() {
  const rev = state.cart.cart_revision;
  if (state.idempotency.revision !== rev || !state.idempotency.key) {
    state.idempotency = { revision: rev, key: generateIdempotencyKey('chk_') };
  }
  return state.idempotency.key;
}

function resetIdempotencyKey() {
  state.idempotency = { revision: null, key: null };
}

async function api(method, path, body = null, options = {}) {
  const headers = { Accept: 'application/json', ...(options.headers || {}) };
  const upper = method.toUpperCase();

  if (upper !== 'GET' && upper !== 'HEAD' && state.csrfToken) {
    headers['X-CSRF-Token'] = state.csrfToken;
  }

  let fetchBody;
  if (body instanceof FormData) {
    fetchBody = body;
  } else if (body !== null && upper !== 'GET' && upper !== 'HEAD') {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }

  let response;
  try {
    response = await fetch(`${API_BASE}${path}`, {
      method: upper,
      credentials: 'same-origin',
      headers,
      body: fetchBody,
    });
  } catch {
    throw { status: 0, code: 'NETWORK_ERROR', message: 'Cannot reach the CampusCart server. Check your LAN connection.' };
  }

  if (response.status === 204) {
    return null;
  }

  let json = null;
  try {
    json = await response.json();
  } catch {
    json = null;
  }

  if (!response.ok) {
    const err = (json && json.error) || {
      code: 'HTTP_' + response.status,
      message: 'Request failed with status ' + response.status,
    };

    if (response.status === 401 && state.user) {
      state.user = null;
      state.wallet = null;
      await refreshSession();
      toast('Your session expired. Please sign in again.');
    } else if (response.status === 403 && err.code === 'CSRF_INVALID') {
      await refreshSession();
    }

    throw { status: response.status, code: err.code, message: err.message, details: err.details || null };
  }

  return json ? json.data : null;
}

function parseRoute() {
  const raw = location.hash.slice(1) || 'shop';
  const orderMatch = raw.match(/^order\/(\d+)$/);
  if (orderMatch) {
    return { name: 'orderDetail', id: Number(orderMatch[1]) };
  }
  const adminOrderMatch = raw.match(/^admin-order\/(\d+)$/);
  if (adminOrderMatch) {
    return { name: 'adminOrderDetail', id: Number(adminOrderMatch[1]) };
  }
  return { name: raw, id: null };
}

function updateNav() {
  const cartLink = document.querySelector('#cart-link');
  const accountLink = document.querySelector('#account-link');
  const adminLink = document.querySelector('#admin-link');
  const ordersLink = document.querySelector('#orders-link');
  const walletLink = document.querySelector('#wallet-link');
  const noticeRight = document.querySelector('#notice-right');

  const isAdmin = state.user && state.user.role === 'admin';
  if (cartLink) cartLink.textContent = `Cart (${state.cart.item_count || 0})`;
  if (accountLink) accountLink.textContent = state.user ? state.user.name.split(' ')[0] : 'Sign in';
  if (adminLink) adminLink.hidden = !isAdmin;
  if (ordersLink) ordersLink.hidden = Boolean(isAdmin);
  if (walletLink) walletLink.hidden = Boolean(isAdmin);
  if (noticeRight) {
    noticeRight.innerHTML = isAdmin
      ? '<a href="#admin">Admin dashboard</a>'
      : state.user
        ? `Signed in as <strong>${esc(state.user.email)}</strong>`
        : '<a href="#admin">Admin portal</a>';
  }
}

async function refreshSession() {
  const data = await api('GET', '/auth/session');
  if (data) {
    state.user = data.user;
    state.csrfToken = data.csrf_token || '';
  }
  updateNav();
}

async function loadProducts(page = 1) {
  const params = new URLSearchParams();
  if (state.search) params.set('q', state.search);
  if (state.category && state.category !== 'All') params.set('category', state.category);
  params.set('page', String(page));
  params.set('limit', '20');

  const data = await api('GET', '/products?' + params.toString());
  state.products = data.items || [];
  state.productsPagination = data.pagination || { page: 1, limit: 20, total: 0, total_pages: 1 };
}

async function loadCategories() {
  state.categories = (await api('GET', '/categories')) || [];
}

async function loadCart() {
  const prevRev = state.cart.cart_revision;
  state.cart = (await api('GET', '/cart')) || state.cart;
  if (state.cart.cart_revision !== prevRev) {
    resetIdempotencyKey();
  }
  updateNav();
}

async function loadWallet(page = 1) {
  if (!state.user || state.user.role !== 'customer') return;
  const [wallet, tx, transfers] = await Promise.all([
    api('GET', '/wallet'),
    api('GET', `/wallet/transactions?page=${page}&limit=20`),
    api('GET', '/wallet/transfers?page=1&limit=15'),
  ]);
  state.wallet = wallet;
  state.walletTx = tx;
  state.walletTransfers = transfers;
}

async function loadOrders(page = 1) {
  if (!state.user || state.user.role !== 'customer') return;
  state.orders = await api('GET', `/orders?page=${page}&limit=20`);
}

async function loadOrderDetail(id, asAdmin = false) {
  state.currentOrder = await api('GET', asAdmin ? `/admin/orders/${id}` : `/orders/${id}`);
}

async function loadAdminData() {
  if (!state.user || state.user.role !== 'admin') return;
  const [dashboard, products, orders, customers, transactions, auditLogs] = await Promise.all([
    api('GET', '/admin/dashboard'),
    api('GET', '/admin/products?limit=50'),
    api('GET', '/admin/orders?limit=30'),
    api('GET', '/admin/customers?limit=30'),
    api('GET', '/admin/transactions?limit=30'),
    api('GET', '/admin/audit-logs?limit=30'),
  ]);
  state.admin = { dashboard, products, orders, customers, transactions, auditLogs };
}

function empty(title, link = '#shop', label = 'Browse products') {
  return `<div class="panel empty"><h3>${esc(title)}</h3><a href="${link}">${esc(label)}</a></div>`;
}

function productArtHtml(p, mini = false) {
  const cls = mini ? 'mini' : 'product-art';
  if (p.image_url) {
    return `<div class="${cls}"><img src="${esc(p.image_url)}" alt="${esc(p.name)}"></div>`;
  }
  return `<div class="${cls}" aria-hidden="true">${esc(p.icon || '📦')}</div>`;
}

function renderCatalog() {
  const catNames = ['All', ...state.categories.map((c) => c.name)];
  if (state.category !== 'All' && !catNames.includes(state.category)) {
    catNames.push(state.category);
  }
  const pg = state.productsPagination;

  return `
    <section class="hero">
      <div>
        <div class="eyebrow">Your campus marketplace</div>
        <h1>Everything you need, right here.</h1>
        <p>Shop electronics, stationery and everyday essentials on your local network with shared inventory, P2P wallet transfers, and PIN-protected simulated payments.</p>
        <a href="#products" data-action="browse">Explore the store</a>
      </div>
      <div class="art" aria-hidden="true">🛍️</div>
    </section>
    <div id="products" class="section-head">
      <div>
        <div class="eyebrow muted">The catalogue</div>
        <h2>Featured products</h2>
      </div>
      <form class="search" data-form="filter">
        <input name="search" aria-label="Search products" placeholder="Search products" value="${esc(state.search)}">
        <select name="category" aria-label="Category">
          ${catNames.map((c) => `<option value="${esc(c)}"${c === state.category ? ' selected' : ''}>${esc(c)}</option>`).join('')}
        </select>
        <button type="submit">Search</button>
      </form>
    </div>
    <div class="grid">
      ${state.products
        .map(
          (p) => `
        <article class="card product">
          ${productArtHtml(p)}
          <div class="eyebrow muted">${esc(p.category)}</div>
          <h3>${esc(p.name)}</h3>
          <p>${esc(p.description)}</p>
          <div class="price">${money(p.price_kobo)}</div>
          <div class="stock ${p.stock <= 1 ? 'low' : ''}">
            ${p.stock === 0 ? 'Out of stock' : `${p.stock} in stock`}
          </div>
          <button data-action="add" data-id="${p.id}" ${p.stock === 0 ? 'disabled' : ''}>
            ${p.stock === 0 ? 'Out of stock' : 'Add to cart'}
          </button>
        </article>`
        )
        .join('')}
    </div>
    ${state.products.length ? '' : empty('No matching products')}
    ${
      pg.total_pages > 1
        ? `<div class="pagination">
            <button class="secondary sm" data-action="products-page" data-page="${pg.page - 1}" ${pg.page <= 1 ? 'disabled' : ''}>Previous</button>
            <span class="small muted">Page ${pg.page} of ${pg.total_pages} (${pg.total} items)</span>
            <button class="secondary sm" data-action="products-page" data-page="${pg.page + 1}" ${pg.page >= pg.total_pages ? 'disabled' : ''}>Next</button>
          </div>`
        : ''
    }`;
}

function renderSummary(isCheckout = false) {
  const totalKobo = state.cart.total_kobo || 0;
  const isCustomer = state.user && state.user.role === 'customer';
  const balanceKobo = state.wallet ? state.wallet.balance_kobo : 0;
  const needsPin = isCustomer && state.wallet && state.wallet.has_pin;
  const pinLocked = isCustomer && state.wallet && state.wallet.pin_locked;
  const canPay =
    isCustomer &&
    state.cart.items.length > 0 &&
    state.cart.is_valid &&
    state.wallet &&
    totalKobo <= balanceKobo &&
    !pinLocked &&
    !state.checkoutBusy;

  return `
    <aside class="panel summary">
      <h2>Order summary</h2>
      <div class="row"><span>Subtotal</span><strong>${money(totalKobo)}</strong></div>
      <div class="row"><span>Delivery</span><span>Free · classroom pickup</span></div>
      <div class="row"><strong>Total</strong><strong class="price">${money(totalKobo)}</strong></div>
      ${
        isCheckout
          ? `${
              isCustomer && state.wallet
                ? `<div class="row"><span>Simulated wallet</span><strong>${money(balanceKobo)}</strong></div>`
                : ''
            }
            ${
              isCustomer && state.wallet && totalKobo > balanceKobo
                ? `<p class="danger small" style="margin-top:10px">Insufficient wallet balance. <a href="#wallet">Fund your simulated wallet</a>.</p>`
                : ''
            }
            ${
              pinLocked
                ? `<p class="danger small" style="margin-top:10px">Your Transaction PIN is temporarily locked. Reset it in <a href="#wallet">Wallet → PIN</a>.</p>`
                : needsPin
                  ? `<div class="pin-box">
                      <label for="checkout-pin">4-Digit Transaction PIN</label>
                      <input id="checkout-pin" class="pin-input" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" value="${esc(state.checkoutPin)}" autocomplete="off">
                      <div class="small muted" style="margin-top:4px">Seeded demo accounts use PIN <code>1234</code></div>
                    </div>`
                  : ''
            }
            <button class="wide" data-action="purchase" ${canPay ? '' : 'disabled'}>
              ${state.checkoutBusy ? 'Processing payment…' : 'Confirm simulated payment'}
            </button>`
          : `<a href="#checkout"><button class="wide" type="button" ${state.cart.is_valid ? '' : 'disabled'}>Proceed to checkout</button></a>`
      }
    </aside>`;
}

function renderCartWarnings() {
  if (!state.cart.warnings || !state.cart.warnings.length) return '';
  return `<div class="alert warn"><strong>Cart attention needed:</strong> ${state.cart.warnings.map((w) => esc(w.message)).join(' · ')}</div>`;
}

function renderCart() {
  const cartItems = state.cart.items || [];
  if (!cartItems.length) {
    return `<h1>Your shopping cart</h1>${empty('Your cart is empty')}`;
  }

  return `
    <div class="section-head">
      <h1>Your shopping cart</h1>
      <button class="secondary sm" data-action="clear-cart">Clear cart</button>
    </div>
    ${renderCartWarnings()}
    <div class="split">
      <div class="panel">
        ${cartItems
          .map(
            (item) => `
          <div class="item">
            ${productArtHtml(item, true)}
            <div class="grow">
              <strong>${esc(item.name)}</strong>
              <div class="muted small">${money(item.price_kobo)} each · ${item.available_stock} in stock</div>
              ${item.quantity > item.available_stock ? `<div class="danger small">Exceeds available stock (${item.available_stock})</div>` : ''}
              <button class="secondary sm" data-action="remove" data-id="${item.product_id}">Remove</button>
            </div>
            <div class="qty">
              <button class="secondary" aria-label="Decrease quantity" data-action="minus" data-id="${item.product_id}" data-qty="${item.quantity}">−</button>
              <strong>${item.quantity}</strong>
              <button class="secondary" aria-label="Increase quantity" data-action="plus" data-id="${item.product_id}" data-qty="${item.quantity}" ${item.quantity >= item.available_stock ? 'disabled' : ''}>+</button>
            </div>
            <strong>${money(item.line_total_kobo)}</strong>
          </div>`
          )
          .join('')}
      </div>
      ${renderSummary(false)}
    </div>`;
}

function renderCheckout() {
  const cartItems = state.cart.items || [];
  if (!cartItems.length) {
    return `<h1>Checkout</h1>${empty('Your cart is empty')}`;
  }

  const isCustomer = state.user && state.user.role === 'customer';
  const isAdmin = state.user && state.user.role === 'admin';

  return `
    <h1>Checkout</h1>
    ${state.checkoutError ? `<div class="alert err">${esc(state.checkoutError)}</div>` : ''}
    ${renderCartWarnings()}
    <div class="split">
      <section class="panel">
        <h2>Simulated wallet payment</h2>
        <p class="muted">Prices, stock availability, Transaction PIN, and wallet balances are verified atomically on the server using InnoDB transactions.</p>
        ${
          !state.user
            ? `<div class="alert warn">Please sign in with a customer account before completing checkout. Your guest cart will be preserved. <a href="#account"><strong>Sign in / Register</strong></a></div>`
            : isAdmin
              ? `<div class="alert err">Administrator accounts cannot place customer orders. Please sign in with a customer account.</div>`
              : `<p>Purchasing as <strong>${esc(state.user.name)}</strong> (${esc(state.user.email)})${state.wallet ? ` · Account <span class="mono">${esc(state.wallet.account_number)}</span>` : ''}</p>`
        }
        ${cartItems
          .map(
            (item) => `
          <div class="row item">
            <span>${esc(item.name)} × ${item.quantity}</span>
            <strong>${money(item.line_total_kobo)}</strong>
          </div>`
          )
          .join('')}
      </section>
      ${renderSummary(true)}
    </div>`;
}

function renderAccount(isRegister = false) {
  if (state.user) {
    return `
      <div class="stack" style="max-width:520px;margin:0 auto">
        <section class="panel">
          <div class="row">
            <div>
              <div class="eyebrow muted">Signed in</div>
              <h1 style="margin-bottom:4px">${esc(state.user.name)}</h1>
              <p class="muted" style="margin-bottom:0">${esc(state.user.email)}</p>
            </div>
            <span class="pill">${esc(state.user.role)}</span>
          </div>
          <p class="small muted" style="margin-top:14px">Member since ${formatDate(state.user.created_at)}</p>
          <div class="actions" style="margin-top:16px">
            ${state.user.role === 'admin' ? '<a href="#admin"><button type="button">Open Admin Dashboard</button></a>' : '<a href="#wallet"><button type="button">View Wallet & Transfers</button></a>'}
            <button class="secondary" data-action="logout">Sign out</button>
          </div>
        </section>
        <section class="panel fields">
          <h3>Update profile</h3>
          <form data-form="profile">
            <label>Full name<input name="name" maxlength="100" value="${esc(state.user.name)}" required></label>
            <label>Current password (only if changing password)<input name="current_password" type="password" autocomplete="current-password"></label>
            <label>New password (min 8 characters)<input name="new_password" type="password" minlength="8" autocomplete="new-password"></label>
            <button class="wide" type="submit">Save profile changes</button>
          </form>
        </section>
      </div>`;
  }

  return `
    <section class="panel form">
      <div class="eyebrow muted">CampusCart account</div>
      <h1>${isRegister ? 'Create your account' : 'Welcome back'}</h1>
      <p class="muted">${
        isRegister
          ? 'Registering automatically creates your simulated CampusCart wallet funded with ₦50,000.00 and secures it with your 4-digit Transaction PIN.'
          : 'Sign in to access your simulated wallet, P2P transfers, checkout, and order history.'
      }</p>
      <form data-form="${isRegister ? 'register' : 'login'}">
        ${
          isRegister
            ? '<label for="name">Full name</label><input id="name" name="name" maxlength="100" placeholder="e.g. Tunde Adebayo" required>'
            : ''
        }
        <label for="email">Email</label>
        <input id="email" name="email" type="email" autocomplete="email" placeholder="student@example.test" required>
        <label for="password">Password</label>
        <input id="password" type="password" name="password" minlength="8" autocomplete="${isRegister ? 'new-password' : 'current-password'}" required>
        ${
          isRegister
            ? '<label for="reg-pin">4-Digit Transaction PIN</label><input id="reg-pin" class="pin-input" name="pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" required>'
            : ''
        }
        <button type="submit">${isRegister ? 'Create account & wallet' : 'Sign in'}</button>
      </form>
      <p class="small" style="margin-top:14px">
        <a href="${isRegister ? '#account' : '#register'}">
          ${isRegister ? 'Already registered? Sign in' : 'New here? Create an account'}
        </a>
      </p>
      ${
        !isRegister
          ? `<div class="hint-box">
              <strong>Classroom test accounts:</strong><br>
              Customer 1: <code>student@example.test</code> / <code>Student1234!</code> (Acct <code>2026000002</code>, PIN <code>1234</code>)<br>
              Customer 2: <code>ada@example.test</code> / <code>Student1234!</code> (Acct <code>2026000003</code>, PIN <code>1234</code>)<br>
              Admin: <code>admin@campuscart.test</code> / <code>Admin1234!</code>
            </div>`
          : ''
      }
    </section>`;
}

function renderWalletActionPanel(w) {
  const tab = state.walletTab;

  let body = '';
  if (tab === 'transfer') {
    body = `
      <h3>Send money to another student</h3>
      <p class="small muted">Instant, atomic user-to-user transfer using their 10-digit account number or email.</p>
      ${
        !w.has_pin
          ? `<div class="alert warn">Set a 4-digit Transaction PIN first before sending transfers. <button class="secondary sm" data-action="wallet-tab" data-tab="pin" style="margin-left:6px">Set PIN</button></div>`
          : w.pin_locked
            ? `<div class="alert err">Your Transaction PIN is temporarily locked. Reset it in the <strong>PIN</strong> tab using your account password.</div>`
            : `<form data-form="transfer">
                <label>Recipient Account # or Email
                  <div class="input-row">
                    <input id="transfer-recipient" name="recipient" value="${esc(state.transferRecipientInput)}" placeholder="2026000003 or ada@example.test" required>
                    <button type="button" class="secondary sm" data-action="verify-recipient">Verify</button>
                  </div>
                </label>
                ${
                  state.verifiedRecipient
                    ? `<div class="verified-badge">Verified: ${esc(state.verifiedRecipient.name)} · <span class="mono">${esc(state.verifiedRecipient.account_number)}</span></div>`
                    : ''
                }
                <label>Amount (NGN)
                  <input name="amount_ngn" type="number" min="1" max="500000" step="1" placeholder="2500" required>
                </label>
                <label>Note (optional)
                  <input name="note" maxlength="160" placeholder="e.g. Lab manual split">
                </label>
                <label>4-Digit Transaction PIN
                  <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" autocomplete="off" required>
                </label>
                <button class="wide" type="submit" ${state.transferBusy ? 'disabled' : ''}>
                  ${state.transferBusy ? 'Sending transfer…' : 'Send transfer'}
                </button>
              </form>`
      }`;
  } else if (tab === 'topup') {
    body = `
      <h3>Simulate wallet funding</h3>
      <p class="small muted">Add simulated NGN funds to test checkout or P2P transfers on your local network.</p>
      <form data-form="topup">
        <label>Amount (NGN)
          <input name="amount_ngn" type="number" min="100" max="500000" step="100" value="10000" required>
        </label>
        <button class="wide" type="submit">Add simulated funds</button>
      </form>`;
  } else {
    body = `
      <h3>${w.has_pin ? 'Change 4-digit Transaction PIN' : 'Set 4-digit Transaction PIN'}</h3>
      <p class="small muted">Your Transaction PIN protects both checkout payments and user-to-user wallet transfers.</p>
      <form data-form="pin">
        ${
          w.has_pin
            ? `<label>Current 4-Digit PIN (or leave blank and enter password below)
                <input class="pin-input" name="current_pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" autocomplete="off">
              </label>
              <label>Account Password (use if resetting a forgotten/locked PIN)
                <input name="password" type="password" autocomplete="current-password">
              </label>`
            : ''
        }
        <label>New 4-Digit PIN
          <input class="pin-input" name="pin" type="password" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="••••" autocomplete="off" required>
        </label>
        <button class="wide" type="submit">${w.has_pin ? 'Update Transaction PIN' : 'Save Transaction PIN'}</button>
      </form>`;
  }

  return `
    <aside class="panel fields">
      <div class="wallet-tabs" role="tablist">
        <button type="button" class="${tab === 'transfer' ? 'active' : ''}" data-action="wallet-tab" data-tab="transfer">Send Money</button>
        <button type="button" class="${tab === 'topup' ? 'active' : ''}" data-action="wallet-tab" data-tab="topup">Top-Up</button>
        <button type="button" class="${tab === 'pin' ? 'active' : ''}" data-action="wallet-tab" data-tab="pin">PIN</button>
      </div>
      ${body}
    </aside>`;
}

function renderWallet() {
  if (!state.user) {
    return `<h1>Virtual wallet</h1>${empty('Sign in to view your simulated wallet', '#account', 'Sign in')}`;
  }
  if (state.user.role !== 'customer') {
    return `<h1>Virtual wallet</h1>${empty('Simulated customer wallets are only available for customer accounts.', '#admin', 'Go to Admin Dashboard')}`;
  }
  if (!state.wallet) {
    return '<h1>Virtual wallet</h1><div class="loading">Loading wallet…</div>';
  }

  const w = state.wallet;
  const txList = state.walletTx.items || [];
  const transfers = state.walletTransfers.items || [];

  return `
    <h1>Virtual wallet</h1>
    <div class="split">
      <div class="stack">
        <div class="wallet" style="margin-bottom:0;max-width:none">
          <div class="row">
            <div class="eyebrow">Available simulated balance</div>
            <span class="pill ${w.pin_locked ? 'err' : w.has_pin ? '' : 'warn'}">
              ${w.pin_locked ? 'PIN Locked' : w.has_pin ? '4-Digit PIN Active' : 'PIN Not Set'}
            </span>
          </div>
          <div class="price">${money(w.balance_kobo)}</div>
          <div class="wallet-meta">
            <span>Account: <strong class="mono">${esc(w.account_number)}</strong></span>
            <span>Currency: <strong>${esc(w.currency)}</strong></span>
            <span>Ledger: <strong>${w.reconciled ? 'Reconciled ✓' : 'Mismatch'}</strong></span>
          </div>
          <p class="small" style="color:#d0e4d7;margin:12px 0 0">Share your account number (<span class="mono">${esc(w.account_number)}</span>) to receive simulated P2P transfers on the LAN.</p>
        </div>

        ${
          transfers.length
            ? `<section class="panel">
                <h2>Recent P2P transfers</h2>
                <div class="table-wrap" style="margin-top:12px">
                  <table>
                    <thead><tr><th>Reference</th><th>Direction</th><th>Counterparty</th><th>Amount</th><th>Note</th><th>Date</th></tr></thead>
                    <tbody>
                      ${transfers
                        .map(
                          (t) => `
                        <tr>
                          <td class="mono">${esc(t.reference)}</td>
                          <td><span class="pill ${t.direction === 'received' ? '' : 'warn'}">${t.direction === 'received' ? 'Received' : 'Sent'}</span></td>
                          <td>${esc(t.counterparty_name)}<div class="small muted mono">${esc(t.counterparty_account)}</div></td>
                          <td><strong class="${t.direction === 'received' ? 'success' : 'danger'}">${t.direction === 'received' ? '+' : '−'}${money(t.amount_kobo)}</strong></td>
                          <td class="small muted">${esc(t.note || '—')}</td>
                          <td class="small muted">${formatDate(t.created_at)}</td>
                        </tr>`
                        )
                        .join('')}
                    </tbody>
                  </table>
                </div>
              </section>`
            : ''
        }

        <section class="panel">
          <h2>Transaction ledger</h2>
          ${
            txList.length
              ? `<div class="table-wrap" style="margin-top:14px">
                  <table>
                    <thead><tr><th>Reference</th><th>Description</th><th>Amount</th><th>Balance After</th><th>Date</th></tr></thead>
                    <tbody>
                      ${txList
                        .map(
                          (tx) => `
                        <tr>
                          <td class="mono">${esc(tx.reference)}</td>
                          <td>${esc(tx.description)}${tx.order_id ? ` · <a href="#order/${tx.order_id}">Receipt</a>` : ''}</td>
                          <td><strong class="${tx.type === 'credit' ? 'success' : 'danger'}">${tx.type === 'credit' ? '+' : '−'}${money(tx.amount_kobo)}</strong></td>
                          <td>${money(tx.balance_after_kobo)}</td>
                          <td class="small muted">${formatDate(tx.created_at)}</td>
                        </tr>`
                        )
                        .join('')}
                    </tbody>
                  </table>
                </div>`
              : '<p class="muted" style="margin-top:12px">No transactions yet.</p>'
          }
        </section>
      </div>
      ${renderWalletActionPanel(w)}
    </div>`;
}

function renderOrders() {
  if (!state.user) {
    return `<h1>Order history</h1>${empty('Sign in to view your orders', '#account', 'Sign in')}`;
  }
  if (state.user.role !== 'customer') {
    return `<h1>Order history</h1>${empty('View all store orders from the Admin Dashboard.', '#admin', 'Open Admin Dashboard')}`;
  }

  const list = state.orders.items || [];
  return `
    <h1>Order history</h1>
    <section class="panel">
      ${
        list.length
          ? `<div class="table-wrap">
              <table>
                <thead><tr><th>Reference</th><th>Items</th><th>Total</th><th>Status</th><th>Date</th><th></th></tr></thead>
                <tbody>
                  ${list
                    .map(
                      (o) => `
                    <tr>
                      <td class="mono">${esc(o.order_ref)}</td>
                      <td>${o.items.map((i) => `${esc(i.product_name)} × ${i.quantity}`).join(', ')}</td>
                      <td><strong>${money(o.total_kobo)}</strong></td>
                      <td><span class="pill">${esc(o.status)}</span></td>
                      <td class="small muted">${formatDate(o.created_at)}</td>
                      <td><a href="#order/${o.id}">View receipt</a></td>
                    </tr>`
                    )
                    .join('')}
                </tbody>
              </table>
            </div>`
          : '<p class="muted">You have not placed any orders yet. <a href="#shop">Start shopping</a>.</p>'
      }
    </section>`;
}

function renderOrderDetail(isAdminView = false) {
  const o = state.currentOrder;
  if (!o) return '<div class="loading">Loading receipt…</div>';

  return `
    <div class="receipt">
      <div class="section-head no-print">
        <a href="${isAdminView ? '#admin' : '#orders'}">← Back to ${isAdminView ? 'Admin Dashboard' : 'Orders'}</a>
        <button class="secondary sm" data-action="print">Print receipt</button>
      </div>
      <section class="panel">
        <div class="receipt-head row">
          <div>
            <div class="eyebrow muted">CampusCart Simulated Payment Receipt</div>
            <h1 style="margin:4px 0">${esc(o.order_ref)}</h1>
            <div class="small muted">Payment Ref: <span class="mono">${esc(o.payment_ref)}</span></div>
          </div>
          <span class="pill">${esc(o.status).toUpperCase()}</span>
        </div>
        <div class="row small" style="margin-bottom:16px">
          <div>
            <strong>Customer:</strong> ${esc(o.customer.name)} (${esc(o.customer.email)})<br>
            ${o.customer.account_number ? `<strong>Wallet Account:</strong> <span class="mono">${esc(o.customer.account_number)}</span>` : ''}
          </div>
          <div class="muted"><strong>Paid on:</strong> ${formatDate(o.created_at)}</div>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>Product</th><th>Unit Price</th><th>Qty</th><th>Line Total</th></tr></thead>
            <tbody>
              ${o.items
                .map(
                  (i) => `
                <tr>
                  <td>${esc(i.product_name)}</td>
                  <td>${money(i.unit_price_kobo)}</td>
                  <td>${i.quantity}</td>
                  <td><strong>${money(i.line_total_kobo)}</strong></td>
                </tr>`
                )
                .join('')}
            </tbody>
          </table>
        </div>
        <div class="row" style="margin-top:18px;padding-top:14px;border-top:2px solid var(--line)">
          <strong>Total Paid (Simulated Wallet)</strong>
          <strong class="price">${money(o.total_kobo)}</strong>
        </div>
        <p class="small muted" style="margin-top:16px;margin-bottom:0">
          CSC 415 LAN E-Commerce Demonstration · Historical unit prices preserved at checkout time.
        </p>
      </section>
    </div>`;
}

function renderAdmin() {
  if (!state.user) {
    return `<h1>Administrator portal</h1>${empty('Administrator sign-in is required to view store management.', '#account', 'Sign in as Administrator')}`;
  }
  if (state.user.role !== 'admin') {
    return `<h1>Access denied</h1><div class="alert err">Your account (${esc(state.user.email)}) does not have administrator privileges.</div><a href="#shop">Return to store</a>`;
  }

  const d = state.admin.dashboard;
  if (!d) return '<h1>Store management</h1><div class="loading">Loading admin dashboard…</div>';

  const tab = state.adminTab;
  const products = state.admin.products.items || [];
  const editingProduct = state.adminEditingId ? products.find((p) => p.id === state.adminEditingId) : null;

  let tabContent = '';

  if (tab === 'inventory') {
    tabContent = `
      ${
        d.low_stock_products && d.low_stock_products.length
          ? `<div class="alert warn"><strong>Low stock alert (≤ ${d.low_stock_threshold}):</strong> ${d.low_stock_products
              .map((p) => `${esc(p.name)} (${p.stock})`)
              .join(' · ')}</div>`
          : ''
      }
      <div class="split">
        <section class="panel table-wrap">
          <div class="row" style="margin-bottom:12px">
            <h3>Inventory (${products.length})</h3>
          </div>
          <table>
            <thead><tr><th>Product</th><th>Price</th><th>Stock</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
              ${products
                .map(
                  (p) => `
                <tr>
                  <td>
                    <strong>${esc(p.name)}</strong>
                    <div class="small muted">${esc(p.category)}</div>
                  </td>
                  <td>${money(p.price_kobo)}</td>
                  <td><strong class="${p.stock <= d.low_stock_threshold ? 'danger' : ''}">${p.stock}</strong></td>
                  <td><span class="pill ${p.is_active ? '' : 'neutral'}">${p.is_active ? 'Active' : 'Inactive'}</span></td>
                  <td>
                    <div class="actions">
                      <button class="secondary sm" data-action="stock-delta" data-id="${p.id}" data-delta="1">+1</button>
                      <button class="secondary sm" data-action="stock-delta" data-id="${p.id}" data-delta="5">+5</button>
                      <button class="secondary sm" data-action="stock-delta" data-id="${p.id}" data-delta="-1" ${p.stock <= 0 ? 'disabled' : ''}>−1</button>
                      <button class="secondary sm" data-action="edit-product" data-id="${p.id}">Edit</button>
                      ${
                        p.is_active
                          ? `<button class="secondary sm" data-action="deactivate-product" data-id="${p.id}">Deactivate</button>`
                          : `<button class="secondary sm" data-action="activate-product" data-id="${p.id}">Activate</button>`
                      }
                    </div>
                  </td>
                </tr>`
                )
                .join('')}
            </tbody>
          </table>
        </section>
        <section class="panel fields">
          ${
            editingProduct
              ? `<div class="row"><h3>Edit product #${editingProduct.id}</h3><button class="secondary sm" data-action="cancel-edit">Cancel</button></div>
                <form data-form="edit-product" data-id="${editingProduct.id}">
                  <label>Name<input name="name" maxlength="120" value="${esc(editingProduct.name)}" required></label>
                  <label>Category<input name="category" maxlength="60" value="${esc(editingProduct.category)}" required></label>
                  <label>Description<textarea name="description" maxlength="2000" required>${esc(editingProduct.description)}</textarea></label>
                  <label>Price (NGN)<input name="price" type="number" min="0.01" max="10000000" step="0.01" value="${(editingProduct.price_kobo / 100).toFixed(2)}" required></label>
                  <label>Icon (emoji)<input name="icon" maxlength="8" value="${esc(editingProduct.icon)}"></label>
                  <button class="wide" type="submit">Save product changes</button>
                </form>
                <hr style="border:0;border-top:1px solid var(--line);margin:18px 0">
                <form data-form="upload-image" data-id="${editingProduct.id}">
                  <label>Upload local product image (PNG/JPG/WEBP, max 2MB)
                    <input type="file" name="image" accept="image/png,image/jpeg,image/webp" required>
                  </label>
                  <button class="secondary wide" type="submit">Upload image</button>
                </form>`
              : `<h3>Add new product</h3>
                <form data-form="product">
                  <label>Name<input name="name" maxlength="120" required></label>
                  <label>Category<input name="category" maxlength="60" placeholder="Electronics" required></label>
                  <label>Description<textarea name="description" maxlength="2000" required></textarea></label>
                  <label>Price (NGN)<input name="price" type="number" min="0.01" max="10000000" step="0.01" required></label>
                  <label>Initial stock<input name="stock" type="number" min="0" max="100000" step="1" required></label>
                  <label>Icon (emoji)<input name="icon" maxlength="8" value="📦"></label>
                  <button class="wide" type="submit">Create product</button>
                </form>`
          }
        </section>
      </div>`;
  } else if (tab === 'orders') {
    const orders = state.admin.orders.items || [];
    tabContent = `
      <section class="panel table-wrap">
        <h3>Store orders (${state.admin.orders.pagination.total})</h3>
        ${
          orders.length
            ? `<table>
                <thead><tr><th>Order Ref</th><th>Customer</th><th>Items</th><th>Total</th><th>Status</th><th>Date</th><th></th></tr></thead>
                <tbody>
                  ${orders
                    .map(
                      (o) => `
                    <tr>
                      <td class="mono">${esc(o.order_ref)}</td>
                      <td>${esc(o.customer.name)}<div class="small muted">${esc(o.customer.email)}</div></td>
                      <td>${o.items.map((i) => `${esc(i.product_name)} × ${i.quantity}`).join(', ')}</td>
                      <td><strong>${money(o.total_kobo)}</strong></td>
                      <td><span class="pill">${esc(o.status)}</span></td>
                      <td class="small muted">${formatDate(o.created_at)}</td>
                      <td><a href="#admin-order/${o.id}">Details</a></td>
                    </tr>`
                    )
                    .join('')}
                </tbody>
              </table>`
            : '<p class="muted">No orders recorded yet.</p>'
        }
      </section>`;
  } else if (tab === 'customers') {
    const customers = state.admin.customers.items || [];
    tabContent = `
      <section class="panel table-wrap">
        <h3>Registered customers (${state.admin.customers.pagination.total})</h3>
        <table>
          <thead><tr><th>Customer</th><th>Account #</th><th>Wallet Balance</th><th>Orders</th><th>Total Spent</th><th>Credit Wallet</th></tr></thead>
          <tbody>
            ${customers
              .map(
                (c) => `
              <tr>
                <td><strong>${esc(c.name)}</strong><div class="small muted">${esc(c.email)}</div></td>
                <td class="mono">${esc(c.account_number || '—')}</td>
                <td><strong>${money(c.balance_kobo)}</strong></td>
                <td>${c.order_count}</td>
                <td>${money(c.total_spent_kobo)}</td>
                <td>
                  <button class="secondary sm" data-action="admin-credit" data-id="${c.id}" data-amount="1000000">+₦10,000</button>
                </td>
              </tr>`
              )
              .join('')}
          </tbody>
        </table>
      </section>`;
  } else if (tab === 'transactions') {
    const txs = state.admin.transactions.items || [];
    tabContent = `
      <section class="panel table-wrap">
        <h3>Wallet transaction monitor (${state.admin.transactions.pagination.total})</h3>
        <table>
          <thead><tr><th>Reference</th><th>Customer</th><th>Type</th><th>Amount</th><th>Balance After</th><th>Date</th></tr></thead>
          <tbody>
            ${txs
              .map(
                (tx) => `
              <tr>
                <td class="mono">${esc(tx.reference)}</td>
                <td>${esc(tx.customer_name)}<div class="small muted">${esc(tx.account_number)}</div></td>
                <td><span class="pill ${tx.type === 'credit' ? '' : 'warn'}">${esc(tx.category)}</span></td>
                <td><strong class="${tx.type === 'credit' ? 'success' : 'danger'}">${tx.type === 'credit' ? '+' : '−'}${money(tx.amount_kobo)}</strong></td>
                <td>${money(tx.balance_after_kobo)}</td>
                <td class="small muted">${formatDate(tx.created_at)}</td>
              </tr>`
              )
              .join('')}
          </tbody>
        </table>
      </section>`;
  } else {
    const logs = state.admin.auditLogs.items || [];
    const topProducts = d.top_products || [];
    tabContent = `
      <div class="stack">
        <section class="panel table-wrap">
          <h3>Top selling products</h3>
          ${
            topProducts.length
              ? `<table>
                  <thead><tr><th>Product</th><th>Units Sold</th><th>Simulated Revenue</th></tr></thead>
                  <tbody>
                    ${topProducts
                      .map(
                        (tp) => `<tr><td>${esc(tp.product_name)}</td><td>${tp.units_sold}</td><td><strong>${money(tp.revenue_kobo)}</strong></td></tr>`
                      )
                      .join('')}
                  </tbody>
                </table>`
              : '<p class="muted">No sales data yet.</p>'
          }
        </section>
        <section class="panel table-wrap">
          <h3>System activity &amp; audit logs</h3>
          <table>
            <thead><tr><th>Action</th><th>Entity</th><th>Actor</th><th>IP</th><th>Date</th></tr></thead>
            <tbody>
              ${logs
                .map(
                  (l) => `
                <tr>
                  <td><span class="pill neutral">${esc(l.action)}</span></td>
                  <td class="small">${esc(l.entity_type)}${l.entity_id ? ' #' + l.entity_id : ''}</td>
                  <td class="small">${l.actor ? esc(l.actor.email) : 'System'}</td>
                  <td class="mono small">${esc(l.ip_address || '—')}</td>
                  <td class="small muted">${formatDate(l.created_at)}</td>
                </tr>`
                )
                .join('')}
            </tbody>
          </table>
        </section>
      </div>`;
  }

  return `
    <div class="section-head">
      <div>
        <div class="eyebrow muted">Administrator · Database backed</div>
        <h1>Store management</h1>
      </div>
      <span class="pill">Live InnoDB</span>
    </div>
    <div class="grid">
      <div class="card"><span class="muted small">Registered Customers</span><div class="price">${d.customer_count}</div></div>
      <div class="card"><span class="muted small">Active Products</span><div class="price">${d.active_product_count} / ${d.product_count}</div></div>
      <div class="card"><span class="muted small">Paid Orders</span><div class="price">${d.order_count}</div></div>
      <div class="card"><span class="muted small">Simulated Revenue</span><div class="price">${money(d.sales_kobo)}</div></div>
      <div class="card"><span class="muted small">Low-Stock Items</span><div class="price ${d.low_stock_count > 0 ? 'danger' : ''}">${d.low_stock_count}</div></div>
    </div>
    <div class="tabs" role="tablist">
      <button class="${tab === 'inventory' ? 'active' : ''}" data-action="admin-tab" data-tab="inventory">Inventory</button>
      <button class="${tab === 'orders' ? 'active' : ''}" data-action="admin-tab" data-tab="orders">Orders</button>
      <button class="${tab === 'customers' ? 'active' : ''}" data-action="admin-tab" data-tab="customers">Customers</button>
      <button class="${tab === 'transactions' ? 'active' : ''}" data-action="admin-tab" data-tab="transactions">Transactions</button>
      <button class="${tab === 'audit' ? 'active' : ''}" data-action="admin-tab" data-tab="audit">Sales &amp; Audit Logs</button>
    </div>
    ${tabContent}`;
}

function render() {
  updateNav();
  if (!state.ready) {
    root.innerHTML = '<div class="loading">Connecting to CampusCart LAN server…</div>';
    return;
  }

  const route = parseRoute();
  switch (route.name) {
    case 'shop':
      root.innerHTML = renderCatalog();
      break;
    case 'cart':
      root.innerHTML = renderCart();
      break;
    case 'checkout':
      root.innerHTML = renderCheckout();
      break;
    case 'account':
      root.innerHTML = renderAccount(false);
      break;
    case 'register':
      root.innerHTML = renderAccount(true);
      break;
    case 'wallet':
      root.innerHTML = renderWallet();
      break;
    case 'orders':
      root.innerHTML = renderOrders();
      break;
    case 'orderDetail':
      root.innerHTML = renderOrderDetail(false);
      break;
    case 'adminOrderDetail':
      root.innerHTML = renderOrderDetail(true);
      break;
    case 'admin':
      root.innerHTML = renderAdmin();
      break;
    default:
      root.innerHTML = renderCatalog();
  }
}

async function syncRouteData() {
  const route = parseRoute();
  state.checkoutError = '';

  try {
    if (route.name === 'shop') {
      await Promise.all([loadProducts(state.productsPagination.page), loadCategories()]);
    } else if (route.name === 'cart') {
      await loadCart();
    } else if (route.name === 'checkout') {
      const jobs = [loadCart()];
      if (state.user && state.user.role === 'customer') {
        jobs.push(loadWallet());
      }
      await Promise.all(jobs);
    } else if (route.name === 'wallet') {
      await loadWallet();
    } else if (route.name === 'orders') {
      await loadOrders();
    } else if (route.name === 'orderDetail') {
      state.currentOrder = null;
      render();
      await loadOrderDetail(route.id, false);
    } else if (route.name === 'adminOrderDetail') {
      state.currentOrder = null;
      render();
      await loadOrderDetail(route.id, true);
    } else if (route.name === 'admin') {
      await loadAdminData();
    }
  } catch (err) {
    toast(err.message || 'Unable to load page data');
  }

  render();
}

document.addEventListener('input', (e) => {
  if (e.target && e.target.id === 'checkout-pin') {
    state.checkoutPin = e.target.value.replace(/\D/g, '').slice(0, 4);
    e.target.value = state.checkoutPin;
  } else if (e.target && e.target.id === 'transfer-recipient') {
    state.transferRecipientInput = e.target.value;
    state.verifiedRecipient = null;
  } else if (e.target && e.target.classList && e.target.classList.contains('pin-input')) {
    e.target.value = e.target.value.replace(/\D/g, '').slice(0, 4);
  }
});

document.addEventListener('click', async (e) => {
  const btn = e.target.closest('[data-action]');
  if (!btn) return;

  const action = btn.dataset.action;
  const id = Number(btn.dataset.id);

  try {
    switch (action) {
      case 'browse':
        e.preventDefault();
        document.querySelector('#products')?.scrollIntoView({ behavior: 'smooth' });
        break;

      case 'products-page': {
        const page = Number(btn.dataset.page);
        await loadProducts(page);
        render();
        window.scrollTo(0, 0);
        break;
      }

      case 'add': {
        btn.disabled = true;
        state.cart = await api('POST', '/cart/items', { product_id: id, quantity: 1 });
        resetIdempotencyKey();
        render();
        toast('Added to cart');
        break;
      }

      case 'plus': {
        const nextQty = Number(btn.dataset.qty) + 1;
        state.cart = await api('PATCH', `/cart/items/${id}`, { quantity: nextQty });
        resetIdempotencyKey();
        render();
        toast('Cart updated');
        break;
      }

      case 'minus': {
        const nextQty = Number(btn.dataset.qty) - 1;
        state.cart =
          nextQty <= 0
            ? await api('DELETE', `/cart/items/${id}`)
            : await api('PATCH', `/cart/items/${id}`, { quantity: nextQty });
        resetIdempotencyKey();
        render();
        toast('Cart updated');
        break;
      }

      case 'remove': {
        state.cart = await api('DELETE', `/cart/items/${id}`);
        resetIdempotencyKey();
        render();
        toast('Removed from cart');
        break;
      }

      case 'clear-cart': {
        state.cart = await api('DELETE', '/cart');
        resetIdempotencyKey();
        render();
        toast('Cart cleared');
        break;
      }

      case 'purchase': {
        if (state.checkoutBusy) return;
        const pinInputEl = document.querySelector('#checkout-pin');
        const enteredPin = pinInputEl ? pinInputEl.value.trim() : state.checkoutPin;
        if (state.wallet && state.wallet.has_pin && !/^\d{4}$/.test(enteredPin)) {
          state.checkoutError = 'Please enter your 4-digit Transaction PIN to confirm payment.';
          toast(state.checkoutError);
          render();
          document.querySelector('#checkout-pin')?.focus();
          return;
        }

        state.checkoutBusy = true;
        state.checkoutError = '';
        render();

        try {
          const idemKey = getCheckoutIdempotencyKey();
          const payload = { cart_revision: state.cart.cart_revision };
          if (state.wallet && state.wallet.has_pin) {
            payload.pin = enteredPin;
          }
          const result = await api('POST', '/checkout', payload, {
            headers: { 'Idempotency-Key': idemKey },
          });
          resetIdempotencyKey();
          state.checkoutPin = '';
          await Promise.all([loadCart(), loadProducts(1), loadWallet(), loadOrders(1)]);
          toast(`Payment successful · ${result.order_ref}`);
          location.hash = `order/${result.order_id}`;
        } catch (err) {
          state.checkoutError = err.message || 'Checkout failed.';
          if (err.status === 409 || err.status === 429) {
            await Promise.all([loadCart(), loadProducts(1), loadWallet()]);
          }
          toast(state.checkoutError);
        } finally {
          state.checkoutBusy = false;
          render();
        }
        break;
      }

      case 'wallet-tab':
        state.walletTab = btn.dataset.tab || 'transfer';
        render();
        break;

      case 'verify-recipient': {
        const input = document.querySelector('#transfer-recipient');
        const q = input ? input.value.trim() : '';
        if (!q) {
          toast('Enter an account number or email to verify');
          return;
        }
        state.transferRecipientInput = q;
        state.verifiedRecipient = await api('GET', '/wallet/recipient?q=' + encodeURIComponent(q));
        toast(`Verified: ${state.verifiedRecipient.name}`);
        render();
        break;
      }

      case 'logout': {
        await api('POST', '/auth/logout');
        state.user = null;
        state.wallet = null;
        state.verifiedRecipient = null;
        state.checkoutPin = '';
        state.orders = { items: [], pagination: { page: 1, limit: 20, total: 0, total_pages: 1 } };
        state.admin.dashboard = null;
        resetIdempotencyKey();
        await Promise.all([refreshSession(), loadCart()]);
        location.hash = 'shop';
        render();
        toast('Signed out');
        break;
      }

      case 'print':
        window.print();
        break;

      case 'admin-tab':
        state.adminTab = btn.dataset.tab || 'inventory';
        state.adminEditingId = null;
        render();
        break;

      case 'stock-delta': {
        const delta = Number(btn.dataset.delta);
        await api('POST', `/admin/products/${id}/stock`, { delta });
        await Promise.all([loadAdminData(), loadProducts(1)]);
        render();
        toast(`Stock updated (${delta > 0 ? '+' : ''}${delta})`);
        break;
      }

      case 'edit-product':
        state.adminEditingId = id;
        render();
        break;

      case 'cancel-edit':
        state.adminEditingId = null;
        render();
        break;

      case 'deactivate-product':
        await api('DELETE', `/admin/products/${id}`);
        await Promise.all([loadAdminData(), loadProducts(1)]);
        render();
        toast('Product deactivated');
        break;

      case 'activate-product':
        await api('PATCH', `/admin/products/${id}`, { is_active: true });
        await Promise.all([loadAdminData(), loadProducts(1)]);
        render();
        toast('Product activated');
        break;

      case 'admin-credit': {
        const amountKobo = Number(btn.dataset.amount);
        await api('POST', `/admin/customers/${id}/wallet/credit`, {
          amount_kobo: amountKobo,
          reason: 'Admin dashboard top-up',
        });
        await loadAdminData();
        render();
        toast(`Credited ${money(amountKobo)} to customer wallet`);
        break;
      }
    }
  } catch (err) {
    toast(err.message || 'Action failed');
    render();
  }
});

document.addEventListener('submit', async (e) => {
  const form = e.target;
  if (!form || !form.dataset || !form.dataset.form) return;
  e.preventDefault();

  const kind = form.dataset.form;
  const fd = new FormData(form);
  const submitBtn = form.querySelector('button[type="submit"], button:not([type])');
  if (submitBtn) submitBtn.disabled = true;

  try {
    switch (kind) {
      case 'filter':
        state.search = String(fd.get('search') || '').trim();
        state.category = String(fd.get('category') || 'All');
        await loadProducts(1);
        render();
        break;

      case 'login': {
        const data = await api('POST', '/auth/login', {
          email: String(fd.get('email') || '').trim(),
          password: String(fd.get('password') || ''),
        });
        state.user = data.user;
        state.csrfToken = data.csrf_token;
        await loadCart();
        toast(`Welcome back, ${data.user.name}`);
        location.hash = data.user.role === 'admin' ? 'admin' : state.cart.item_count > 0 ? 'cart' : 'shop';
        await syncRouteData();
        break;
      }

      case 'register': {
        const data = await api('POST', '/auth/register', {
          name: String(fd.get('name') || '').trim(),
          email: String(fd.get('email') || '').trim(),
          password: String(fd.get('password') || ''),
          pin: String(fd.get('pin') || '').trim(),
        });
        state.user = data.user;
        state.csrfToken = data.csrf_token;
        state.wallet = data.wallet;
        await loadCart();
        toast(`Account & wallet created (${money(data.wallet.balance_kobo)})`);
        location.hash = state.cart.item_count > 0 ? 'cart' : 'wallet';
        await syncRouteData();
        break;
      }

      case 'profile': {
        const payload = { name: String(fd.get('name') || '').trim() };
        const newPw = String(fd.get('new_password') || '');
        if (newPw) {
          payload.current_password = String(fd.get('current_password') || '');
          payload.new_password = newPw;
        }
        state.user = await api('PATCH', '/auth/me', payload);
        toast('Profile updated');
        render();
        break;
      }

      case 'transfer': {
        if (state.transferBusy) return;
        state.transferBusy = true;
        render();
        try {
          const amountKobo = Math.round(Number(fd.get('amount_ngn')) * 100);
          const recipient = String(fd.get('recipient') || '').trim();
          const note = String(fd.get('note') || '').trim();
          const pin = String(fd.get('pin') || '').trim();
          const res = await api(
            'POST',
            '/wallet/transfer',
            { recipient, amount_kobo: amountKobo, note, pin },
            { headers: { 'Idempotency-Key': generateIdempotencyKey('trf_') } }
          );
          state.verifiedRecipient = null;
          state.transferRecipientInput = '';
          await loadWallet(1);
          toast(`Sent ${money(res.amount_kobo)} to ${res.recipient.name} (${res.reference})`);
        } finally {
          state.transferBusy = false;
          render();
        }
        break;
      }

      case 'pin': {
        const payload = { pin: String(fd.get('pin') || '').trim() };
        const curPin = String(fd.get('current_pin') || '').trim();
        const pw = String(fd.get('password') || '');
        if (curPin) payload.current_pin = curPin;
        if (pw) payload.password = pw;
        await api('POST', '/wallet/pin', payload);
        await loadWallet(1);
        toast('4-digit Transaction PIN saved');
        render();
        break;
      }

      case 'topup': {
        const ngn = Number(fd.get('amount_ngn'));
        const kobo = Math.round(ngn * 100);
        const res = await api('POST', '/wallet/topup', { amount_kobo: kobo });
        await loadWallet(1);
        render();
        toast(`Wallet funded with ${money(res.transaction.amount_kobo)}`);
        break;
      }

      case 'product': {
        const priceKobo = Math.round(Number(fd.get('price')) * 100);
        const stock = Number(fd.get('stock'));
        await api('POST', '/admin/products', {
          name: String(fd.get('name') || '').trim(),
          category: String(fd.get('category') || '').trim(),
          description: String(fd.get('description') || '').trim(),
          price_kobo: priceKobo,
          stock,
          icon: String(fd.get('icon') || '📦').trim() || '📦',
        });
        form.reset();
        await Promise.all([loadAdminData(), loadProducts(1), loadCategories()]);
        render();
        toast('Product added to database');
        break;
      }

      case 'edit-product': {
        const pid = Number(form.dataset.id);
        const priceKobo = Math.round(Number(fd.get('price')) * 100);
        await api('PATCH', `/admin/products/${pid}`, {
          name: String(fd.get('name') || '').trim(),
          category: String(fd.get('category') || '').trim(),
          description: String(fd.get('description') || '').trim(),
          price_kobo: priceKobo,
          icon: String(fd.get('icon') || '📦').trim() || '📦',
        });
        state.adminEditingId = null;
        await Promise.all([loadAdminData(), loadProducts(1), loadCategories()]);
        render();
        toast('Product updated');
        break;
      }

      case 'upload-image': {
        const pid = Number(form.dataset.id);
        await api('POST', `/admin/products/${pid}/image`, fd);
        state.adminEditingId = null;
        await Promise.all([loadAdminData(), loadProducts(1)]);
        render();
        toast('Product image uploaded');
        break;
      }
    }
  } catch (err) {
    if (err.status === 429) {
      await loadWallet(1);
      render();
    }
    toast(err.message || 'Request failed');
  } finally {
    if (submitBtn) submitBtn.disabled = false;
  }
});

window.addEventListener('hashchange', () => {
  window.scrollTo(0, 0);
  syncRouteData();
});

async function init() {
  render();
  try {
    await refreshSession();
    await Promise.all([loadProducts(1), loadCategories(), loadCart()]);
    state.ready = true;
    await syncRouteData();
  } catch (err) {
    state.ready = true;
    root.innerHTML = `<div class="panel empty"><h3>Unable to reach CampusCart API</h3><p class="muted">${esc(err.message || 'Ensure Apache/PHP and MariaDB are running.')}</p></div>`;
  }
}

init();
