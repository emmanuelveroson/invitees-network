/* INVITEES NETWORK API client  -  supports root or /wifi subfolder install */
(function () {
  function detectBase() {
    if (typeof window.INVITEES_BASE === "string") {
      return window.INVITEES_BASE.replace(/\/$/, "");
    }
    if (typeof window.DIMARIA_API_BASE === "string" && window.DIMARIA_API_BASE.endsWith("/api")) {
      return window.DIMARIA_API_BASE.slice(0, -4);
    }
    var scripts = document.getElementsByTagName("script");
    for (var i = 0; i < scripts.length; i++) {
      var src = scripts[i].src || "";
      var marker = "/assets/js/api.js";
      var idx = src.indexOf(marker);
      if (idx !== -1) {
        try {
          var u = new URL(src, location.href);
          return u.pathname.slice(0, u.pathname.indexOf(marker)) || "";
        } catch (e) { /* ignore */ }
      }
    }
    if (location.pathname.indexOf("/wifi/") === 0 || location.pathname === "/wifi") {
      return "/wifi";
    }
    return "";
  }

  var BASE = detectBase();
  var API_BASE = BASE + "/api";
  window.INVITEES_BASE = BASE;
  window.DIMARIA_API_BASE = API_BASE;

  async function request(path, options) {
    options = options || {};
    var opts = {
      credentials: "same-origin",
      headers: Object.assign({ "Content-Type": "application/json" }, options.headers || {}),
    };
    Object.keys(options).forEach(function (k) {
      if (k !== "headers" && k !== "body") opts[k] = options[k];
    });
    if (options.body && typeof options.body === "object" && !(options.body instanceof FormData)) {
      opts.body = JSON.stringify(options.body);
    } else if (options.body !== undefined) {
      opts.body = options.body;
    }
    var res = await fetch(API_BASE + path, opts);
    var data = null;
    try {
      data = await res.json();
    } catch (e) {
      data = { ok: false, message: "Invalid JSON response" };
    }
    if (!res.ok || data.ok === false) {
      var err = new Error((data && data.message) || "Request failed");
      err.status = res.status;
      err.data = data;
      throw err;
    }
    return data;
  }

  function url(path) {
    path = path || "/";
    if (/^https?:\/\//i.test(path)) return path;
    if (path.charAt(0) !== "/") path = "/" + path;
    return BASE + path;
  }

  window.dimariaApi = {
    base: API_BASE,
    root: BASE,
    url: url,
    get: function (path) { return request(path, { method: "GET" }); },
    post: function (path, body) { return request(path, { method: "POST", body: body }); },
    del: function (path, body) { return request(path, { method: "DELETE", body: body || {} }); },
    delete: function (path, body) { return request(path, { method: "DELETE", body: body || {} }); },
    health: function () { return request("/health"); },
    login: function (body) { return request("/auth/login", { method: "POST", body: body }); },
    register: function (body) { return request("/auth/register", { method: "POST", body: body }); },
    logout: function () { return request("/auth/logout", { method: "POST", body: {} }); },
    me: function () { return request("/auth/me"); },
    verifyOtp: function (body) { return request("/auth/otp/verify", { method: "POST", body: body }); },
    resendOtp: function (body) { return request("/auth/otp/resend", { method: "POST", body: body }); },
    forgot: function (body) { return request("/auth/forgot", { method: "POST", body: body }); },
    reset: function (body) { return request("/auth/reset", { method: "POST", body: body }); },
  };
  // Public product alias  -  INVITEES NETWORK (legacy dimariaApi kept for compatibility)
  window.inviteesApi = window.dimariaApi;

  function rewriteRootLinks() {
    if (!BASE) return;
    document.querySelectorAll('a[href="/"]').forEach(function (a) {
      a.setAttribute("href", BASE + "/");
    });
  }
  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", rewriteRootLinks);
  } else {
    rewriteRootLinks();
  }
})();
