/* Di Maria API client — talks to /api on the same origin */
(function () {
  const API_BASE = window.DIMARIA_API_BASE || "/api";

  async function request(path, options = {}) {
    const opts = {
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", ...(options.headers || {}) },
      ...options,
    };
    if (opts.body && typeof opts.body === "object" && !(opts.body instanceof FormData)) {
      opts.body = JSON.stringify(opts.body);
    }
    const res = await fetch(API_BASE + path, opts);
    let data = null;
    try {
      data = await res.json();
    } catch (e) {
      data = { ok: false, message: "Invalid JSON response" };
    }
    if (!res.ok || data.ok === false) {
      const err = new Error((data && data.message) || "Request failed");
      err.status = res.status;
      err.data = data;
      throw err;
    }
    return data;
  }

  window.dimariaApi = {
    base: API_BASE,
    get: (path) => request(path, { method: "GET" }),
    post: (path, body) => request(path, { method: "POST", body }),
    health: () => request("/health"),
    login: (body) => request("/auth/login", { method: "POST", body }),
    register: (body) => request("/auth/register", { method: "POST", body }),
    logout: () => request("/auth/logout", { method: "POST", body: {} }),
    me: () => request("/auth/me"),
    verifyOtp: (body) => request("/auth/otp/verify", { method: "POST", body }),
    forgot: (body) => request("/auth/forgot", { method: "POST", body }),
    reset: (body) => request("/auth/reset", { method: "POST", body }),
  };
})();
