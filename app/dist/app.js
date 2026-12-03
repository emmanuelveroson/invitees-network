const BASE = (typeof window !== 'undefined' && window.INVITEES_BASE) || (typeof location !== 'undefined' && location.pathname.indexOf('/wifi') === 0 ? '/wifi' : '');
const API = BASE + '/api';
const abs = (p) => BASE + (String(p).charAt(0) === '/' ? p : '/' + p);

const DASH = {
  superadmin: abs('/pages/super-admin.html'),
  bizowner: abs('/pages/agent-admin.html'),
  installer: abs('/pages/agent-installer.html'),
  reseller: abs('/pages/reseller.html'),
  manager: abs('/pages/manager.html'),
};

const links = [
  { label: 'Home', href: abs('/') },
  { label: 'How we charge', href: abs('/pricing') },
  { label: 'Partner program', href: abs('/become-wakala'), badge: 'NEW' },
  { label: 'About', href: abs('/about') },
  { label: 'Contact', href: abs('/contact') },
];

async function api(path, options = {}) {
  const res = await fetch(API + path, {
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', ...(options.headers || {}) },
    ...options,
    body: options.body && typeof options.body === 'object' ? JSON.stringify(options.body) : options.body,
  });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data.ok === false) throw new Error(data.message || 'Request failed');
  return data;
}

function header(activePath) {
  return `
    <header class="site-header">
      <div class="header-inner">
        <a class="brand" href="${abs("/")}" aria-label="INVITEES NETWORK home"><img class="brand-logo" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" /></a>
        <button class="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false"><span></span><span></span><span></span></button>
        <nav class="main-nav" aria-label="Main navigation">
          ${links.map(({ label, href, badge }) => `<a class="nav-link ${abs(activePath) === href ? 'is-active' : ''}" href="${href}">${label}${badge ? '<span class="new-badge">NEW</span>' : ''}</a>`).join('')}
        </nav>
        <div class="header-actions"><a class="sign-in" href="${abs("/login")}">Sign in</a><a class="button button-small" href="${abs("/pages/auth/register.html")}">Open account</a></div>
      </div>
    </header>`;
}

function footer() {
  return `
    <footer class="site-footer">
      <div class="footer-inner">
        <div class="footer-about">
          <a class="brand footer-brand" href="${abs("/")}" aria-label="INVITEES NETWORK home"><img class="brand-logo" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" /></a>
          <p>Multi-tenant WiFi billing for Tanzanian operators — vouchers, Snippe payments, MikroTik automation, and partner commissions. No monthly packages.</p>
        </div>
        <div class="footer-column"><h3>Company</h3><ul><li><a href="${abs("/about")}">About</a></li><li><a href="${abs("/pricing")}">How we charge</a></li><li><a href="${abs("/contact")}">Contact</a></li></ul></div>
        <div class="footer-column"><h3>Product</h3><ul><li><a href="${abs("/become-wakala")}">Partner program</a></li><li><a href="${abs("/login")}">Sign in</a></li><li><a href="${abs("/pages/portal.html")}">Captive portal</a></li></ul></div>
        <div class="footer-column"><h3>Support</h3><ul><li><a href="mailto:info@inviteesnetwork.com">info@inviteesnetwork.com</a></li><li><a href="tel:+255745745009">+255 745 745 009</a></li></ul></div>
      </div>
      <div class="footer-bottom"><span>© 2026 INVITEES NETWORK.</span><span data-fee-footer>Pay only when you earn — live usage fees.</span></div>
    </footer>`;
}

function featureRow(title, copy) {
  return `<article class="feature-row"><h3>${title}</h3><p>${copy}</p></article>`;
}

function homePage() {
  return `<main class="home-page">
    <section class="home-hero">
      <div class="hero-atmosphere" aria-hidden="true"></div>
      <div class="hero-grain" aria-hidden="true"></div>
      <div class="hero-content">
        <img class="hero-brand" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" />
        <h1>WiFi billing that only charges when money moves</h1>
        <p>Run hotspots, vouchers, Snippe payments and MikroTik from one console — no monthly packages.</p>
        <div class="hero-actions">
          <a class="button" href="${abs("/pages/auth/register.html")}">Open a business account</a>
          <a class="button button-ghost" href="${abs("/login")}">Sign in</a>
        </div>
      </div>
    </section>

    <section class="section fee-section" id="fees">
      <div class="section-container">
        <div class="section-heading">
          <span class="eyebrow">HOW INVITEES NETWORK CHARGES</span>
          <h2>No packages. Pay on activity.</h2>
          <p>You keep control of your prices. We take a clear cut only when customers pay or when you withdraw.</p>
        </div>
        <div class="fee-layout">
          <div class="fee-block">
            <span class="fee-kicker">Every customer transaction</span>
            <p class="fee-figure" data-fee-service>2%</p>
            <p class="fee-label">Service commission</p>
            <p class="fee-copy">Applied on successful WiFi sales that credit your wallet. Transparent on every settlement.</p>
          </div>
          <div class="fee-divider" aria-hidden="true"></div>
          <div class="fee-block">
            <span class="fee-kicker">Every wallet withdrawal</span>
            <p class="fee-figure" data-fee-withdraw>6%</p>
            <p class="fee-label">Withdrawal fee</p>
            <p class="fee-copy">Charged only when you cash out. Leave funds in wallet and this fee does not apply.</p>
          </div>
        </div>
        <div class="fee-actions">
          <a class="button" href="${abs("/pages/auth/register.html")}">Start free</a>
          <a class="text-link" href="${abs("/pricing")}">See the full fee policy <span aria-hidden="true">→</span></a>
        </div>
      </div>
    </section>

    <section class="partner-strip">
      <div class="section-container partner-inner">
        <div>
          <span class="eyebrow">PARTNER PROGRAM</span>
          <h2>Invite operators. Earn while they grow.</h2>
          <p>Agents and partners onboard WiFi businesses and earn recurring commission from eligible activity.</p>
        </div>
        <a class="text-link" href="${abs("/become-wakala")}">Explore Partner Program <span aria-hidden="true">→</span></a>
      </div>
    </section>

    <section class="section feature-section">
      <div class="section-container">
        <div class="section-heading left">
          <span class="eyebrow">PLATFORM</span>
          <h2>One workspace for the whole hotspot</h2>
          <p>Replace spreadsheets and manual RouterOS scripts with a single INVITEES NETWORK console.</p>
        </div>
        <div class="feature-stack">
          ${featureRow('MikroTik automation', 'API onboarding, hotspot defaults, walled garden, and the invitees user profile pushed for you.')}
          ${featureRow('Snippe mobile money', 'USSD push collections with voucher issue the moment payment clears.')}
          ${featureRow('Branded captive portal', 'Customers buy packages or redeem vouchers on a portal you control.')}
          ${featureRow('Multi-tenant isolation', 'Every business, wallet, and router stays scoped to its own tenant.')}
          ${featureRow('Live operations', 'Sessions, router health, collections, and support tickets in one place.')}
          ${featureRow('Partner commissions', 'Resellers and install agents tracked with clear earnings and payouts.')}
        </div>
      </div>
    </section>

    <section class="section hardware-section">
      <div class="section-container hardware-layout">
        <div>
          <span class="eyebrow">HARDWARE</span>
          <h2>MikroTik ready today</h2>
          <p>Hotspot, RADIUS helpers, bandwidth queues, and portal URL provisioning. Additional vendors can follow once your core site is live.</p>
          <ul class="hardware-points">
            <li>RouterOS API + WireGuard-friendly setups</li>
            <li>invitees hotspot user profile auto-provision</li>
            <li>Captive portal deep-link per tenant</li>
          </ul>
        </div>
        <div class="hardware-panel" aria-hidden="true">
          <span>RouterOS</span>
          <strong>INVITEES</strong>
          <em>Hotspot · API · Sync</em>
        </div>
      </div>
    </section>

    <section class="closing-cta">
      <div class="cta-inner">
        <h2>Ready when your customers are</h2>
        <p data-fee-cta>Open an account, connect a router, and start collecting — usage fees only, no monthly packages.</p>
        <div class="hero-actions">
          <a class="button" href="${abs("/pages/auth/register.html")}">Open account</a>
          <a class="button button-ghost" href="${abs("/contact")}">Talk to us</a>
        </div>
      </div>
    </section>
  </main>`;
}

function pricingPage() {
  return `<main class="pricing-page">
    <section class="pricing-intro">
      <div class="pricing-intro-content">
        <span class="eyebrow">FEE POLICY</span>
        <h1>Simple charges. No monthly packages.</h1>
        <p>INVITEES NETWORK does not sell Starter, Business, or Economic plans. You pay only when money moves through the platform. Rates below update live from Super Admin.</p>
      </div>
    </section>
    <section class="section pricing-detail">
      <div class="section-container fee-detail-grid">
        <article class="fee-detail">
          <h2><span data-fee-service>2%</span> service commission</h2>
          <p>Taken on every successful customer transaction that credits a business wallet (voucher sales, portal packages, and related collections).</p>
          <ul>
            <li>Calculated on the paid amount</li>
            <li>Shown against wallet activity</li>
            <li>Same rate for all active tenants</li>
          </ul>
        </article>
        <article class="fee-detail">
          <h2><span data-fee-withdraw>6%</span> withdrawal fee</h2>
          <p>Applied only when a business withdraws wallet balance to mobile money or bank payout rails.</p>
          <ul>
            <li>Fee = live withdrawal % of the withdrawn amount</li>
            <li>Net payout = amount minus fee</li>
            <li>No fee while funds stay in wallet</li>
          </ul>
        </article>
      </div>
      <div class="section-container custom-plan">
        <h2>Start without a subscription</h2>
        <p>Register as a business owner, verify your phone, then connect MikroTik and go live.</p>
        <a class="button button-dark" href="${abs("/pages/auth/register.html")}">Create business account</a>
      </div>
    </section>
  </main>`;
}

function aboutPage() {
  return `<main class="about-page"><section class="about-hero"><div class="narrow-container"><span class="eyebrow">ABOUT INVITEES NETWORK</span><h1>Software built for ISPs and WiFi operators</h1><p>INVITEES NETWORK is a multi-tenant WiFi billing platform for Tanzania — customers, packages, MikroTik routers, Snippe payments, vouchers and support in one place. Revenue is usage-based: 2% on transactions and 6% on withdrawals.</p></div></section><section class="about-facts"><div class="narrow-container fact-grid"><article><strong>2%</strong><span>Service fee</span></article><article><strong>6%</strong><span>Withdrawal fee</span></article><article><strong>MikroTik</strong><span>Automation ready</span></article><article><strong>Snippe</strong><span>Mobile money</span></article></div></section><section class="section about-purpose"><div class="narrow-container"><h2>What INVITEES NETWORK does</h2><p>From router provisioning to customer payments, the platform replaces spreadsheets and manual scripts. Business owners run hotspots; agents install and earn; resellers sell vouchers; customers pay and connect.</p><div class="about-contact"><h2>Get in touch</h2><p>Questions about fees, onboarding or partnerships? We are based in Tanzania and reply within one business day.</p><a class="text-link" href="${abs("/contact")}">Visit the contact page <span aria-hidden="true">→</span></a></div></div></section></main>`;
}

function contactPage() {
  return `<main class="contact-page"><section class="contact-intro"><div><span class="eyebrow">WE'RE HERE TO HELP</span><h1>Contact Us</h1><p>Questions about fees, onboarding, or getting started? Send a message and we will help.</p></div></section><section class="contact-content"><div class="contact-grid"><div class="contact-details"><h2>INVITEES NETWORK support</h2><p>Share a little about your service and what you need help with.</p><a href="mailto:info@inviteesnetwork.com"><span class="contact-icon">✉</span><span><b>Email</b><small>info@inviteesnetwork.com</small></span></a><a href="tel:+255745745009"><span class="contact-icon">⌕</span><span><b>Phone</b><small>+255 745 745 009</small></span></a><div class="response-note"><b>Response times</b><span>We usually reply within one business day.</span></div></div><form class="contact-form" id="contactForm"><h2>Send a message</h2><label for="contact-name">Your name <span>*</span></label><input id="contact-name" name="name" autocomplete="name" required /><label for="contact-email">Email address <span>*</span></label><input id="contact-email" name="email" type="email" autocomplete="email" required /><label for="contact-phone">Phone (optional)</label><input id="contact-phone" name="phone" type="tel" autocomplete="tel" /><label for="contact-subject">Subject <span>*</span></label><input id="contact-subject" name="subject" required /><label for="contact-message">Message <span>*</span></label><textarea id="contact-message" name="message" rows="4" required></textarea><button class="button button-dark" type="submit">Send message</button><p class="form-feedback" role="status" aria-live="polite"></p></form></div></section></main>`;
}

function partnerPage() {
  return `<main class="partner-page"><section class="partner-hero"><div class="partner-layout"><div class="partner-copy"><span class="eyebrow eyebrow-light">INVITEES NETWORK PARTNER PROGRAM</span><h1>Grow your network. Grow your income.</h1><p>Introduce local WiFi operators to INVITEES NETWORK and earn while eligible accounts stay active. Operators pay 2% per sale and 6% on withdrawal — no packages to sell.</p><div class="partner-stats"><div><strong>Recurring</strong><span>Partner earnings</span></div><div><strong>SMS + email</strong><span>Earning alerts</span></div><div><strong>Dashboard</strong><span>Track referrals</span></div></div><ol><li>Create a partner profile</li><li>Verify your phone OTP</li><li>Sign in and start referring</li></ol></div><div class="partner-form"><span class="form-kicker">START EARNING</span><h2>Join the partner program</h2><p>Already have an account? <a href="${abs("/login")}">Sign in</a></p><form class="partner-form-fields" id="partnerForm"><div class="partner-field"><label for="partner-name">Full name</label><input id="partner-name" name="name" autocomplete="name" required /></div><div class="partner-field"><label for="partner-email">Email address</label><input id="partner-email" name="email" type="email" autocomplete="email" required /></div><div class="partner-field partner-field-wide"><label for="partner-phone">Mobile number</label><input id="partner-phone" name="phone" type="tel" autocomplete="tel" required placeholder="07XXXXXXXX" /></div><div class="partner-field"><label for="partner-password">Create password</label><input id="partner-password" name="password" type="password" autocomplete="new-password" required /></div><div class="partner-field"><label for="partner-confirm">Confirm password</label><input id="partner-confirm" name="password_confirmation" type="password" autocomplete="new-password" required /></div><div class="partner-consents"><label class="check-row"><input type="checkbox" name="updates" /><span>Send partner updates by email.</span></label><label class="check-row"><input type="checkbox" name="terms" required /><span>I accept the terms and privacy notice.</span></label></div><button class="button button-dark" type="submit">Create partner account</button><p class="form-small">You will receive an OTP by SMS to verify your phone.</p><p class="form-feedback" role="status" aria-live="polite"></p></form></div></div></section></main>`;
}

function loginPage() {
  return `<main class="login-page"><section class="login-layout"><form class="login-form" id="loginForm"><a class="brand login-brand" href="${abs("/")}" aria-label="INVITEES NETWORK home"><img class="brand-logo" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" /></a><h1>Sign in</h1><p>Access your INVITEES NETWORK account. We open the right dashboard from your email.</p><label for="login-email">Email or phone</label><input id="login-email" name="email" type="text" autocomplete="username" required /><label for="login-password">Password</label><input id="login-password" name="password" type="password" autocomplete="current-password" required /><button class="button button-dark" type="submit">Sign in</button><p class="form-feedback" role="status" aria-live="polite"></p><a class="login-help" href="${abs("/pages/auth/register.html")}">New business? Get started</a><a class="login-help" href="mailto:info@inviteesnetwork.com">Need help? Contact support</a></form></section></main>`;
}

let path = window.location.pathname.replace(/\/$/, '') || '/';
if (BASE && path.indexOf(BASE) === 0) {
  path = path.slice(BASE.length) || '/';
}
const page = path === '/pricing' ? pricingPage() : path === '/become-wakala' ? partnerPage() : path === '/about' ? aboutPage() : path === '/contact' ? contactPage() : path === '/login' ? loginPage() : homePage();
const titles = { '/': 'INVITEES NETWORK — Multi-Tenant WiFi Billing', '/pricing': 'How we charge — INVITEES NETWORK', '/become-wakala': 'Partner program — INVITEES NETWORK', '/about': 'About — INVITEES NETWORK', '/contact': 'Contact — INVITEES NETWORK', '/login': 'Sign in — INVITEES NETWORK' };
document.title = titles[path] || titles['/'];
document.getElementById('app').innerHTML = `${header(path)}${page}${footer()}`;

document.querySelector('.menu-toggle')?.addEventListener('click', (event) => {
  const button = event.currentTarget;
  const isExpanded = button.getAttribute('aria-expanded') === 'true';
  button.setAttribute('aria-expanded', String(!isExpanded));
  button.setAttribute('aria-label', isExpanded ? 'Open navigation' : 'Close navigation');
  document.querySelector('.main-nav')?.classList.toggle('nav-open', !isExpanded);
});

function setFeedback(form, text, isError = false) {
  const feedback = form.querySelector('.form-feedback');
  if (!feedback) return;
  feedback.textContent = text;
  feedback.style.color = isError ? '#b42318' : '#008236';
}

document.getElementById('loginForm')?.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const btn = form.querySelector('button[type="submit"]');
  btn.disabled = true;
  setFeedback(form, 'Signing in…');
  try {
    const res = await api('/auth/login', {
      method: 'POST',
      body: {
        identifier: form.email.value.trim(),
        password: form.password.value,
      },
    });
    const user = res.user;
    localStorage.setItem('dimaria_session', JSON.stringify({
      id: user.id,
      role: user.role,
      name: user.name,
      initials: user.initials,
      who: user.who,
      tenant_id: user.tenant_id,
    }));
    location.href = DASH[user.role] || abs('/pages/agent-admin.html');
  } catch (err) {
    setFeedback(form, err.message || 'Sign-in failed', true);
    btn.disabled = false;
  }
});

document.getElementById('contactForm')?.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const btn = form.querySelector('button[type="submit"]');
  btn.disabled = true;
  setFeedback(form, 'Sending…');
  try {
    await api('/contact', {
      method: 'POST',
      body: {
        name: form.name.value.trim(),
        email: form.email.value.trim(),
        phone: form.phone.value.trim(),
        subject: form.subject.value.trim(),
        message: form.message.value.trim(),
      },
    });
    setFeedback(form, 'Message sent. We will reply soon.');
    form.reset();
  } catch (err) {
    setFeedback(form, err.message || 'Could not send message', true);
  } finally {
    btn.disabled = false;
  }
});

document.getElementById('partnerForm')?.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.currentTarget;
  const btn = form.querySelector('button[type="submit"]');
  btn.disabled = true;
  setFeedback(form, 'Creating account…');
  try {
    const res = await api('/partners/apply', {
      method: 'POST',
      body: {
        name: form.name.value.trim(),
        email: form.email.value.trim(),
        phone: form.phone.value.trim(),
        password: form.password.value,
        password_confirmation: form.password_confirmation.value,
      },
    });
    const phone = res.data?.phone || form.phone.value.trim();
    location.href = abs(`/pages/auth/verify-otp.html?ctx=signup&phone=${encodeURIComponent(phone)}`);
  } catch (err) {
    setFeedback(form, err.message || 'Could not create partner account', true);
    btn.disabled = false;
  }
});

(async function hydrateLiveFees() {
  try {
    const fees = await api('/fees');
    const svc = Number(fees.service_fee_percent || 2);
    const wd = Number(fees.withdraw_fee_percent || 6);
    const svcLabel = `${svc}%`;
    const wdLabel = `${wd}%`;
    document.querySelectorAll('[data-fee-service]').forEach((el) => { el.textContent = svcLabel; });
    document.querySelectorAll('[data-fee-withdraw]').forEach((el) => { el.textContent = wdLabel; });
    document.querySelectorAll('[data-fee-footer]').forEach((el) => {
      el.textContent = `Pay only when you earn — ${svc}% service · ${wd}% withdrawal.`;
    });
    document.querySelectorAll('[data-fee-cta]').forEach((el) => {
      el.textContent = `Open an account, connect a router, and start collecting — charged at ${svc}% per sale and ${wd}% on withdrawal.`;
    });
  } catch (_err) {
    // keep markup defaults
  }
})();
