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
  { label: 'Pricing', href: abs('/pricing') },
  { label: 'Partner program', href: abs('/become-wakala'), badge: 'NEW' },
  { label: 'About', href: abs('/about') },
  { label: 'Contact', href: abs('/contact') },
];

const plans = [
  { code: 'starter', name: 'Starter Plan', price: 'TZS 15,000', annual: 'or TZS 170,000 billed annually', featured: false, items: ['200 customers', '1 router', '1 site', '2 staff accounts'] },
  { code: 'business', name: 'Business Plan', price: 'TZS 25,000', annual: 'or TZS 280,000 billed annually', featured: true, items: ['400 customers', '10 routers', '10 sites', '10 staff accounts'] },
  { code: 'economic', name: 'Economic Plan', price: 'TZS 35,000', annual: 'or TZS 399,000 billed annually', featured: false, items: ['1,000 customers', '20 routers', '16 sites', '20 staff accounts'] },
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
        <div class="header-actions"><a class="sign-in" href="${abs("/login")}">Sign in</a><a class="button button-small" href="${abs("/pricing")}">Get started</a></div>
      </div>
    </header>`;
}

function footer() {
  return `
    <footer class="site-footer">
      <div class="footer-inner">
        <div class="footer-about">
          <a class="brand footer-brand" href="${abs("/")}" aria-label="INVITEES NETWORK home"><img class="brand-logo" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" /></a>
          <p>Multi-tenant WiFi billing and ISP management for Tanzanian operators — vouchers, payments, routers and support in one place.</p>
        </div>
        <div class="footer-column"><h3>Company</h3><ul><li><a href="${abs("/about")}">About</a></li><li><a href="${abs("/pricing")}">Pricing</a></li><li><a href="${abs("/contact")}">Contact</a></li></ul></div>
        <div class="footer-column"><h3>Product</h3><ul><li><a href="${abs("/become-wakala")}">Partner program</a></li><li><a href="${abs("/login")}">Sign in</a></li><li><a href="${abs("/pages/portal.html")}">Captive portal</a></li></ul></div>
        <div class="footer-column"><h3>Support</h3><ul><li><a href="mailto:info@inviteesnetwork.com">info@inviteesnetwork.com</a></li><li><a href="tel:+255745745009">+255 745 745 009</a></li></ul></div>
      </div>
      <div class="footer-bottom"><span>© 2026 INVITEES NETWORK.</span><span>Owned and maintained for Tanzanian ISPs.</span></div>
    </footer>`;
}

function featureCard(icon, title, copy) {
  return `<article class="feature-card"><span class="feature-icon" aria-hidden="true">${icon}</span><h3>${title}</h3><p>${copy}</p></article>`;
}

function dashboardMockup(variant) {
  return `<img class="dashboard-screen" src="${abs("/dashboard-${variant}.svg")}" alt="INVITEES NETWORK dashboard preview" />`;
}

function planCard(plan, headingTag = 'h3') {
  return `<article class="plan-card ${plan.featured ? 'plan-featured' : ''}">${plan.featured ? '<span class="popular-tag">POPULAR</span>' : ''}<${headingTag}>${plan.name}</${headingTag}><p class="plan-price"><strong>${plan.price}</strong><span>/ month</span></p><p class="plan-intro">${plan.annual || 'Billed monthly. Cancel anytime.'}</p><ul>${plan.items.map((item) => `<li><span>✓</span>${item}</li>`).join('')}</ul><a class="button ${plan.featured ? '' : 'button-outline'}" href="${abs("/login")}">Get Started</a></article>`;
}

function homePage() {
  const features = [
    ['⌁', 'MikroTik automation', 'One-command RouterOS onboarding with WireGuard, API and RADIUS configured automatically.'],
    ['◉', 'Local payment gateways', 'Snippe mobile money USSD push, with Selcom and other gateways as fallback.'],
    ['▤', 'Hotspot vouchers', 'Generate, sell and track prepaid WiFi vouchers with a branded captive portal.'],
    ['▦', 'Multi-tenant by design', 'Run multiple ISP businesses from one installation with strict data isolation.'],
    ['⌖', 'Live network visibility', 'Real-time sessions, bandwidth, router health and collections on one dashboard.'],
    ['♡', 'Customer support built in', 'Ticketing with SMS and email notifications so customers always know what is happening.'],
  ];
  const hardware = [
    ['MikroTik', 'Ready', 'RouterOS hotspot, PPPoE automation, RADIUS and bandwidth queues.'],
    ['TP-Link Omada', 'Coming soon', 'Cloud voucher workflows and multi-AP hotspot sites.'],
    ['Ubiquiti UniFi', 'Coming soon', 'Professional hotspot billing beyond native UniFi tools.'],
    ['Ruijie / Reyee', 'Coming soon', 'Cloud vouchers and mixed-vendor site support.'],
  ];
  return `<main class="home-page">
    <section class="home-hero">
      <div class="hero-content"><span class="eyebrow eyebrow-light">BUILT FOR TANZANIAN ISPS AND WIFI OPERATORS</span><h1>Run your WiFi business <span style="color:#ffb066">on autopilot</span></h1><p>INVITEES NETWORK gives ISPs and WiFi operators complete control over customers, packages, billing, MikroTik routers, payments, vouchers and support — all from one platform.</p><div class="hero-actions"><a class="button" href="${abs("/login")}">Get Started</a><a class="button button-ghost" href="${abs("/login")}">Log In</a></div><span class="hero-note">Plans for Tanzanian Wi‑Fi operators</span></div>
      <div class="hero-orbit orbit-one"></div><div class="hero-orbit orbit-two"></div>
    </section>
    <section class="partner-strip"><div class="section-container partner-inner"><div><span class="eyebrow">PARTNER PROGRAM</span><h2>Introducing INVITEES NETWORK Partners</h2><p>Help WiFi businesses go live and earn recurring commission through one partner dashboard.</p></div><a class="text-link" href="${abs("/become-wakala")}">Explore Partner Program <span aria-hidden="true">→</span></a></div></section>
    <section class="section feature-section"><div class="section-container"><div class="section-heading"><span class="eyebrow">ONE CONNECTED WORKSPACE</span><h2>Everything an ISP needs, in one place</h2><p>From router provisioning to customer payments, INVITEES NETWORK replaces spreadsheets and manual scripts.</p></div><div class="feature-grid">${features.map((feature) => featureCard(...feature)).join('')}</div></div></section>
    <section class="section demo-section"><div class="narrow-container"><div class="section-heading"><span class="eyebrow">SEE IT IN ACTION</span><h2>See INVITEES NETWORK in action</h2><p>Follow service activity, customer accounts, and team workflows from one dashboard.</p></div><div class="demo-grid"><article class="demo-card">${dashboardMockup('blue')}<h3>Everyday overview</h3><p>Revenue, sessions and router health in one place.</p></article><article class="demo-card">${dashboardMockup('orange')}<h3>Operational detail</h3><p>Move from a quick summary to the work your team needs to do next.</p></article></div></div></section>
    <section class="section pricing-section"><div class="section-container"><div class="section-heading"><span class="eyebrow">SIMPLE, TRANSPARENT PRICING</span><h2>Simple, transparent pricing</h2><p>Clear plans for hotspot operators.</p></div><div class="plans-grid">${plans.map((plan) => planCard(plan)).join('')}</div><a class="text-link centered-link" href="${abs("/pricing")}">Compare all plan details <span aria-hidden="true">→</span></a></div></section>
    <section class="section hardware-section"><div class="section-container"><div class="section-heading"><span class="eyebrow">ROUTER AGNOSTIC</span><h2>Supported hardware</h2><p>MikroTik is ready today, with more vendors on the way.</p></div><div class="hardware-grid">${hardware.map(([name, subtitle, copy], index) => `<article class="hardware-card"><span class="hardware-symbol" aria-hidden="true">${['⌘', '⌁', '◉', '⌖'][index]}</span><h3>${name}</h3><span class="card-label">${subtitle}</span><p>${copy}</p><ul><li>Cloud user management</li><li>Bandwidth control</li><li>Voucher portal</li><li>Live status</li></ul></article>`).join('')}</div></div></section>
    <section class="closing-cta"><div class="cta-inner"><h2>Ready to run your WiFi business properly?</h2><p>Start INVITEES NETWORK today.</p><div class="hero-actions"><a class="button" href="${abs("/login")}">Get Started</a><a class="button button-ghost" href="${abs("/contact")}">Talk to Us</a></div></div></section>
  </main>`;
}

function pricingPage() {
  return `<main class="pricing-page"><section class="pricing-intro"><div class="pricing-intro-content"><span class="eyebrow">CLEAR, FLEXIBLE OPTIONS</span><h1>Simple, transparent pricing</h1><p>Choose a plan that fits your network. Upgrade anytime. Upgrade anytime as you grow.</p></div></section><section class="section pricing-detail"><div class="section-container"><div class="plans-grid">${plans.map((plan) => planCard(plan, 'h2')).join('')}</div><div class="custom-plan"><h2>Need something custom?</h2><p>High-volume operators can talk to us about Enterprise capacity and onboarding.</p><a class="button button-dark" href="${abs("/contact")}">Contact our team</a></div></div></section></main>`;
}

function aboutPage() {
  return `<main class="about-page"><section class="about-hero"><div class="narrow-container"><span class="eyebrow">ABOUT INVITEES NETWORK</span><h1>Software built for ISPs and WiFi operators</h1><p>INVITEES NETWORK is a multi-tenant WiFi billing and ISP management platform for Tanzania — customers, packages, MikroTik routers, mobile-money payments, vouchers and support in one place.</p></div></section><section class="about-facts"><div class="narrow-container fact-grid"><article><strong>Multi-tenant</strong><span>Strict isolation</span></article><article><strong>MikroTik</strong><span>Automation ready</span></article><article><strong>Snippe</strong><span>Mobile money</span></article><article><strong>24/7</strong><span>Network visibility</span></article></div></section><section class="section about-purpose"><div class="narrow-container"><h2>What INVITEES NETWORK does</h2><p>From router provisioning to customer payments, the platform replaces spreadsheets and manual scripts. Business owners run hotspots; agents install and earn commission; resellers sell vouchers; customers pay and connect.</p><div class="about-contact"><h2>Get in touch</h2><p>Questions about plans, onboarding or partnerships? We are based in Tanzania and reply within one business day.</p><a class="text-link" href="${abs("/contact")}">Visit the contact page <span aria-hidden="true">→</span></a></div></div></section></main>`;
}

function contactPage() {
  return `<main class="contact-page"><section class="contact-intro"><div><span class="eyebrow">WE'RE HERE TO HELP</span><h1>Contact Us</h1><p>Questions about the platform, plan options, or getting started? Send a message and we will help.</p></div></section><section class="contact-content"><div class="contact-grid"><div class="contact-details"><h2>INVITEES NETWORK support</h2><p>Share a little about your service and what you need help with.</p><a href="mailto:info@inviteesnetwork.com"><span class="contact-icon">✉</span><span><b>Email</b><small>info@inviteesnetwork.com</small></span></a><a href="tel:+255745745009"><span class="contact-icon">⌕</span><span><b>Phone</b><small>+255 745 745 009</small></span></a><div class="response-note"><b>Response times</b><span>We usually reply within one business day.</span></div></div><form class="contact-form" id="contactForm"><h2>Send a message</h2><label for="contact-name">Your name <span>*</span></label><input id="contact-name" name="name" autocomplete="name" required /><label for="contact-email">Email address <span>*</span></label><input id="contact-email" name="email" type="email" autocomplete="email" required /><label for="contact-phone">Phone (optional)</label><input id="contact-phone" name="phone" type="tel" autocomplete="tel" /><label for="contact-subject">Subject <span>*</span></label><input id="contact-subject" name="subject" required /><label for="contact-message">Message <span>*</span></label><textarea id="contact-message" name="message" rows="4" required></textarea><button class="button button-dark" type="submit">Send message</button><p class="form-feedback" role="status" aria-live="polite"></p></form></div></section></main>`;
}

function partnerPage() {
  return `<main class="partner-page"><section class="partner-hero"><div class="partner-layout"><div class="partner-copy"><span class="eyebrow eyebrow-light">INVITEES NETWORK PARTNER PROGRAM</span><h1>Grow your network. Grow your income.</h1><p>Introduce local WiFi operators to INVITEES NETWORK and earn recurring commission while eligible accounts remain active.</p><div class="partner-stats"><div><strong>1%</strong><span>Agent install commission</span></div><div><strong>Ongoing</strong><span>While the business pays</span></div><div><strong>SMS + email</strong><span>Earning alerts</span></div></div><ol><li>Create a partner profile</li><li>Verify your phone OTP</li><li>Sign in and start referring</li></ol></div><div class="partner-form"><span class="form-kicker">START EARNING</span><h2>Join the partner program</h2><p>Already have an account? <a href="${abs("/login")}">Sign in</a></p><form class="partner-form-fields" id="partnerForm"><div class="partner-field"><label for="partner-name">Full name</label><input id="partner-name" name="name" autocomplete="name" required /></div><div class="partner-field"><label for="partner-email">Email address</label><input id="partner-email" name="email" type="email" autocomplete="email" required /></div><div class="partner-field partner-field-wide"><label for="partner-phone">Mobile number</label><input id="partner-phone" name="phone" type="tel" autocomplete="tel" required placeholder="07XXXXXXXX" /></div><div class="partner-field"><label for="partner-password">Create password</label><input id="partner-password" name="password" type="password" autocomplete="new-password" required /></div><div class="partner-field"><label for="partner-confirm">Confirm password</label><input id="partner-confirm" name="password_confirmation" type="password" autocomplete="new-password" required /></div><div class="partner-consents"><label class="check-row"><input type="checkbox" name="updates" /><span>Send partner updates by email.</span></label><label class="check-row"><input type="checkbox" name="terms" required /><span>I accept the terms and privacy notice.</span></label></div><button class="button button-dark" type="submit">Create partner account</button><p class="form-small">You will receive an OTP by SMS to verify your phone.</p><p class="form-feedback" role="status" aria-live="polite"></p></form></div></div></section></main>`;
}

function loginPage() {
  return `<main class="login-page"><section class="login-layout"><form class="login-form" id="loginForm"><a class="brand login-brand" href="${abs("/")}" aria-label="INVITEES NETWORK home"><img class="brand-logo" src="${abs("/invitees-network-logo.png")}" alt="INVITEES NETWORK" /></a><h1>Sign in</h1><p>Access your INVITEES NETWORK account.</p><label for="login-email">Email or phone</label><input id="login-email" name="email" type="text" autocomplete="username" required /><label for="login-password">Password</label><input id="login-password" name="password" type="password" autocomplete="current-password" required /><button class="button button-dark" type="submit">Sign in</button><p class="form-feedback" role="status" aria-live="polite"></p><a class="login-help" href="${abs("/pages/auth/register.html")}">New business? Get started</a><a class="login-help" href="mailto:info@inviteesnetwork.com">Need help? Contact support</a></form></section></main>`;
}

let path = window.location.pathname.replace(/\/$/, '') || '/';
if (BASE && path.indexOf(BASE) === 0) {
  path = path.slice(BASE.length) || '/';
}
const page = path === '/pricing' ? pricingPage() : path === '/become-wakala' ? partnerPage() : path === '/about' ? aboutPage() : path === '/contact' ? contactPage() : path === '/login' ? loginPage() : homePage();
const titles = { '/': 'INVITEES NETWORK — Multi-Tenant WiFi Billing', '/pricing': 'Pricing — INVITEES NETWORK', '/become-wakala': 'Partner program — INVITEES NETWORK', '/about': 'About — INVITEES NETWORK', '/contact': 'Contact — INVITEES NETWORK', '/login': 'Sign in — INVITEES NETWORK' };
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
    location.href = `/pages/auth/verify-otp.html?ctx=signup&phone=${encodeURIComponent(phone)}`;
  } catch (err) {
    setFeedback(form, err.message || 'Could not create partner account', true);
    btn.disabled = false;
  }
});
