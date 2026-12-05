/* ============================================================
   INVITEES NETWORK  -  AUTH LOGIC
   Uses PHP session API (/api/auth/*) via assets/js/api.js.
   Keeps a localStorage mirror for fast UI population.
   (Legacy localStorage key dimaria_session kept for compatibility.)
   ============================================================ */
(function(){
  const SESSION_KEY = "dimaria_session";
  const PENDING_KEY  = "dimaria_pending_signup";
  const USE_API = window.DIMARIA_USE_API !== false;

  const ROLES = {
    superadmin: { label:"Super Admin",    dash:"../super-admin.html",   who:"Super Admin", initials:"SA" },
    bizowner:   { label:"Business Owner", dash:"../agent-admin.html",   who:"Owner",        initials:"BO" },
    manager:    { label:"Manager",        dash:"../manager.html",       who:"Manager",      initials:"MG" },
    installer:  { label:"Agent",          dash:"../agent-installer.html", who:"Agent",      initials:"AG" },
    reseller:   { label:"Reseller",       dash:"../reseller.html",      who:"Reseller",     initials:"RS" },
  };
  window.DIMARIA_ROLES = ROLES;

  function getSession(){
    try{ return JSON.parse(localStorage.getItem(SESSION_KEY) || "null"); }catch(e){ return null; }
  }
  function setSession(s){ localStorage.setItem(SESSION_KEY, JSON.stringify(s)); }
  function clearSession(){ localStorage.removeItem(SESSION_KEY); }

  function qs(name){ return new URLSearchParams(location.search).get(name); }

  function apiReady(){
    return USE_API && window.dimariaApi;
  }

  function mirrorUser(user){
    const meta = ROLES[user.role] || ROLES.bizowner;
    const name = user.full_name || user.name || user.who || meta.who;
    const session = {
      id: user.id,
      role: user.role,
      name: name,
      initials: user.initials || String(name).trim().charAt(0).toUpperCase() || meta.initials,
      who: user.who || meta.who,
      tenant_id: user.tenant_id,
      phone: user.phone,
      email: user.email,
      refNumber: user.reference_number || null,
    };
    setSession(session);
    return session;
  }

  function setBusy(btn, label){
    if(!btn) return;
    btn.disabled = true;
    btn.innerHTML = '<i data-lucide="loader-2" class="spin" style="width:15px;height:15px"></i> ' + label;
    if(window.lucide) lucide.createIcons();
  }

  function showFormError(form, message){
    let box = form.querySelector("[data-auth-error]");
    if(!box){
      box = document.createElement("div");
      box.dataset.authError = "1";
      box.style.cssText = "margin:10px 0 0;padding:10px 12px;border-radius:10px;background:rgba(219,84,97,.12);color:var(--danger);font-size:12.5px;font-weight:700;";
      form.prepend(box);
    }
    box.textContent = message;
  }

  /* ---------------- Guard ---------------- */
  function guard(requiredRole){
    const s = getSession();
    const allowed = Array.isArray(requiredRole)
      ? requiredRole.filter(Boolean)
      : (requiredRole ? [requiredRole] : null);
    if(!s || (allowed && !allowed.includes(s.role))){
      const roleHint = allowed && allowed.length === 1 ? allowed[0] : null;
      const target = roleHint ? "login.html?role="+encodeURIComponent(roleHint) : "login.html";
      location.replace("auth/"+target);
      return null;
    }
    const displayName = s.name || s.who || "User";
    document.querySelectorAll(".profile-chip .who, .profile-dropdown .who, .pd-head .pd-name").forEach(el=>{
      el.textContent = displayName;
    });
    document.querySelectorAll(".profile-chip .avatar").forEach(el=> el.textContent = s.initials || (displayName[0]||"U").toUpperCase());
    const roleLabel = (ROLES[s.role] && ROLES[s.role].label) || s.who || s.role || "";
    document.querySelectorAll(".profile-chip .role, .profile-dropdown .role, .pd-head .pd-role").forEach(el=>{
      if(roleLabel) el.textContent = roleLabel;
    });
    initProfileMenu();

    if(apiReady()){
      const syncMe = (attempt) => {
        dimariaApi.me().then(res=>{
          if(res.user){
            const next = mirrorUser(res.user);
            if(allowed && !allowed.includes(next.role)){
              location.replace("auth/login.html");
              return;
            }
            const nm = next.name || next.who || displayName;
            document.querySelectorAll(".profile-chip .who, .profile-dropdown .who, .pd-head .pd-name").forEach(el=>{
              el.textContent = nm;
            });
            document.querySelectorAll(".profile-chip .avatar").forEach(el=>{
              el.textContent = next.initials || (nm[0]||"U").toUpperCase();
            });
            const rl = (ROLES[next.role] && ROLES[next.role].label) || next.who || next.role || "";
            document.querySelectorAll(".profile-chip .role, .profile-dropdown .role, .pd-head .pd-role").forEach(el=>{
              if(rl) el.textContent = rl;
            });
            initProfileMenu();
          }
        }).catch((err)=>{
          const status = err && err.status;
          // Only force logout on real unauthenticated — not network/5xx blips.
          if(status === 401){
            clearSession();
            location.replace("auth/login.html");
            return;
          }
          if((attempt || 0) < 1){
            setTimeout(() => syncMe((attempt || 0) + 1), 700);
          }
        });
      };
      syncMe(0);
    }
    return s;
  }

  async function logout(){
    try{ if(apiReady()) await dimariaApi.logout(); }catch(e){}
    clearSession();
    location.href = "auth/login.html";
  }
  window.dimariaLogout = logout;

  function initProfileMenu(){
    document.querySelectorAll(".profile-menu").forEach(menu=>{
      const chip = menu.querySelector(".profile-chip");
      const dd = menu.querySelector(".profile-dropdown");
      if(!chip || !dd || chip.dataset.profileBound === "1") return;
      chip.dataset.profileBound = "1";
      chip.setAttribute("role", "button");
      chip.setAttribute("tabindex", "0");
      chip.setAttribute("aria-haspopup", "menu");
      const toggle = (e)=>{
        e.preventDefault();
        e.stopPropagation();
        document.querySelectorAll(".profile-dropdown.open").forEach(other=>{
          if(other !== dd) other.classList.remove("open");
        });
        dd.classList.toggle("open");
        chip.setAttribute("aria-expanded", dd.classList.contains("open") ? "true" : "false");
      };
      chip.addEventListener("click", toggle);
      chip.addEventListener("keydown", (e)=>{
        if(e.key === "Enter" || e.key === " ") toggle(e);
      });
    });
    // Legacy markup: chip + dropdown as siblings without .profile-menu
    document.querySelectorAll(".profile-chip").forEach(chip=>{
      if(chip.closest(".profile-menu") || chip.dataset.profileBound === "1") return;
      const dd = chip.parentElement && chip.parentElement.querySelector(".profile-dropdown");
      if(!dd) return;
      chip.dataset.profileBound = "1";
      chip.addEventListener("click", (e)=>{
        e.stopPropagation();
        dd.classList.toggle("open");
      });
    });
    if(!window.__inviteesProfileOutsideClick){
      window.__inviteesProfileOutsideClick = true;
      document.addEventListener("click", ()=>{
        document.querySelectorAll(".profile-dropdown.open").forEach(dd=>dd.classList.remove("open"));
        document.querySelectorAll(".profile-chip[aria-expanded='true']").forEach(chip=>{
          chip.setAttribute("aria-expanded", "false");
        });
      });
    }
    document.querySelectorAll("[data-action='logout']").forEach(btn=>{
      if(btn.dataset.logoutBound === "1") return;
      btn.dataset.logoutBound = "1";
      btn.addEventListener("click", (e)=>{ e.stopPropagation(); logout(); });
    });
  }

  function initRoleTabs(){
    const tabs = document.querySelectorAll(".role-tab");
    if(!tabs.length) return;
    const preset = qs("role");
    tabs.forEach(t=>{
      if(preset && t.dataset.role === preset) t.classList.add("active");
      t.addEventListener("click", ()=>{
        tabs.forEach(x=>x.classList.remove("active"));
        t.classList.add("active");
        syncRoleFields(t.dataset.role);
        document.dispatchEvent(new CustomEvent("dimaria-role-change", { detail:t.dataset.role }));
      });
    });
    if(!document.querySelector(".role-tab.active") && tabs[0]) tabs[0].classList.add("active");
    syncRoleFields(activeRole());
  }
  function syncRoleFields(role){
    document.querySelectorAll("[data-field='business']").forEach(el=>{
      el.style.display = role === 'reseller' ? 'none' : '';
    });
    document.querySelectorAll("[data-field='invite']").forEach(el=>{
      el.style.display = role === 'reseller' ? '' : 'none';
    });
  }
  function activeRole(){
    const t = document.querySelector(".role-tab.active");
    return t ? t.dataset.role : "bizowner";
  }

  function initPasswordToggle(){
    document.querySelectorAll(".trail-btn[data-toggle-pass]").forEach(btn=>{
      btn.addEventListener("click", ()=>{
        const input = btn.closest(".input-wrap").querySelector("input");
        const showing = input.type === "text";
        input.type = showing ? "password" : "text";
        btn.innerHTML = showing
          ? '<i data-lucide="eye"></i>'
          : '<i data-lucide="eye-off"></i>';
        if(window.lucide) lucide.createIcons();
      });
    });
  }

  function initCheckbox(){
    document.querySelectorAll(".checkbox").forEach(cb=>{
      cb.addEventListener("click", ()=> cb.classList.toggle("checked"));
    });
  }

  function scorePassword(pw){
    let score = 0;
    if(pw.length >= 6) score++;
    if(pw.length >= 10) score++;
    if(/[A-Z]/.test(pw) && /[a-z]/.test(pw)) score++;
    if(/[0-9]/.test(pw) && /[^A-Za-z0-9]/.test(pw)) score++;
    return Math.min(score, 4);
  }
  function initStrengthMeter(){
    const input = document.querySelector("[data-strength-input]");
    const meter = document.querySelector(".strength-meter");
    const label = document.querySelector(".strength-label");
    if(!input || !meter) return;
    const bars = meter.querySelectorAll("i");
    const labels = ["Dhaifu sana","Dhaifu","Wastani","Nzuri","Imara sana"];
    input.addEventListener("input", ()=>{
      const s = input.value ? scorePassword(input.value) : 0;
      bars.forEach((b,i)=>{ b.className = i < s ? "on"+s : ""; });
      if(label) label.textContent = input.value ? "Nguvu ya password: "+labels[s] : "";
    });
  }

  function initInstallerField(){
    const refField = document.querySelector("[data-field='reference']");
    const note = document.querySelector("[data-field='installer']");
    const hideForInstaller = document.querySelectorAll("[data-field='hide-installer']");
    const installerOnly = document.querySelector("[data-field='installer-only']");
    if(!refField && !note) return;
    const apply = (role)=>{
      const show = role === "installer";
      if(refField) refField.style.display = show ? "" : "none";
      if(note) note.style.display = show ? "flex" : "none";
      hideForInstaller.forEach(el=> el.style.display = show ? "none" : "");
      if(installerOnly) installerOnly.style.display = show ? "" : "none";
    };
    document.addEventListener("dimaria-role-change", (e)=> apply(e.detail));
    apply(activeRole());
  }

  function initSignupFields(){
    const bizField = document.querySelector("[data-field='business']");
    const inviteField = document.querySelector("[data-field='invite']");
    if(!bizField && !inviteField) return;
    const apply = (role)=>{
      if(bizField){
        bizField.style.display = role === "bizowner" ? "" : "none";
        const label = bizField.querySelector("label");
        if(label) label.textContent = "Jina la Biashara / Hotspot";
      }
      if(inviteField) inviteField.style.display = role === "reseller" ? "" : "none";
    };
    document.addEventListener("dimaria-role-change", (e)=> apply(e.detail));
    apply(activeRole());
  }

  function initOtpBoxes(){
    const boxes = document.querySelectorAll(".otp-boxes input");
    if(!boxes.length) return;
    boxes.forEach((box, i)=>{
      box.addEventListener("input", ()=>{
        box.value = box.value.replace(/[^0-9]/g,"").slice(0,1);
        if(box.value && boxes[i+1]) boxes[i+1].focus();
      });
      box.addEventListener("keydown", (e)=>{
        if(e.key === "Backspace" && !box.value && boxes[i-1]) boxes[i-1].focus();
      });
      box.addEventListener("paste", (e)=>{
        const text = (e.clipboardData.getData("text")||"").replace(/[^0-9]/g,"");
        if(!text) return;
        e.preventDefault();
        text.split("").slice(0, boxes.length).forEach((ch, idx)=>{ if(boxes[idx]) boxes[idx].value = ch; });
        boxes[Math.min(text.length, boxes.length-1)].focus();
      });
    });
    boxes[0].focus();
  }

  function initResendTimer(){
    const b = document.querySelector("[data-resend]");
    if(!b) return;
    let t = 45;
    let timer = null;
    b.classList.add("disabled");
    const startCooldown = ()=>{
      if(timer) clearTimeout(timer);
      b.classList.add("disabled");
      const tick = ()=>{
        if(t <= 0){
          b.textContent = "Tuma tena msimbo";
          b.classList.remove("disabled");
          return;
        }
        b.textContent = "Tuma tena baada ya "+t+"s";
        t--;
        timer = setTimeout(tick, 1000);
      };
      tick();
    };
    startCountdown();
    b.addEventListener("click", async ()=>{
      if(b.classList.contains("disabled")) return;
      const ctx = qs("ctx") || "signup";
      const purpose = ctx === "reset" ? "reset" : (ctx === "login" ? "login" : "signup");
      const pending = (()=>{ try{return JSON.parse(localStorage.getItem(PENDING_KEY)||"null");}catch(e){return null;} })();
      const phone = (pending && pending.phone) || qs("phone") || "";
      b.classList.add("disabled");
      b.textContent = "Inatuma…";
      try{
        if(!apiReady()) throw new Error("API haipatikani");
        const res = await dimariaApi.resendOtp({ phone, purpose });
        const d = (res && res.data) || {};
        localStorage.setItem(PENDING_KEY, JSON.stringify(Object.assign({}, pending || {}, {
          phone: d.phone || phone,
          phone_hint: d.phone_hint || (pending && pending.phone_hint) || null,
          email_hint: d.email_hint || (pending && pending.email_hint) || null,
          channels: d.channels || [],
          sms_ok: !!d.sms_ok,
          sms_skipped: !!d.sms_skipped,
          email_ok: !!d.email_ok,
          otp_demo: d.otp_demo || null,
          ctx: purpose,
        })));
        const lede = document.getElementById("otpLede");
        if(lede){
          const phoneHint = d.phone_hint || phone || "namba yako";
          const emailHint = d.email_hint || null;
          if(purpose === "signup" && d.email_ok && (d.sms_skipped || !d.sms_ok)){
            lede.innerHTML = 'Tumetuma msimbo tena kwa <b>email</b>'+(emailHint?' (<b>'+emailHint+'</b>)':'')+'. Angalia inbox/Spam.';
          } else if(d.email_ok && d.sms_ok){
            lede.innerHTML = 'Tumetuma msimbo tena kwa <b>email</b>'+(emailHint?' (<b>'+emailHint+'</b>)':'')+' na <b>SMS</b> (<b>'+phoneHint+'</b>).';
          } else if(d.sms_ok){
            lede.innerHTML = 'Email haikufanikiwa — tumetuma msimbo tena kwa <b>SMS</b> kwenda <b>'+phoneHint+'</b>.';
          } else if(d.email_ok){
            lede.innerHTML = 'Tumetuma msimbo tena kwa <b>email</b>'+(emailHint?' (<b>'+emailHint+'</b>)':'')+'. Angalia inbox/spam.';
          } else {
            lede.innerHTML = 'Hatukuweza kutuma SMS wala email. Hakikisha namba/email ni sahihi, kisha jaribu tena.';
          }
        }
        if(d.otp_demo){
          alert("Dev OTP: " + d.otp_demo);
        }
      }catch(err){
        alert(err.message || "Imeshindikana kutuma OTP tena");
      }
      t = 45;
      startCountdown();
    });
  }

  function initLoginForm(){
    const form = document.querySelector("#loginForm");
    if(!form) return;
    form.addEventListener("submit", async (e)=>{
      e.preventDefault();
      const idField = form.querySelector("[name='identifier']");
      const passField = form.querySelector("[name='password']");
      const fields = [idField, passField];
      let ok = true;
      fields.forEach(f=>{
        const wrap = f.closest(".field");
        if(!f.value.trim()){ wrap.classList.add("has-error"); ok = false; }
        else wrap.classList.remove("has-error");
      });
      if(!ok) return;

      const btn = form.querySelector("button[type=submit]");
      setBusy(btn, "Inaingia…");

      try{
        if(apiReady()){
          const res = await dimariaApi.login({
            identifier: idField.value.trim(),
            password: passField.value,
          });
          if(res.needs_otp || (res.data && res.data.needs_otp)){
            const d = res.data || res;
            localStorage.setItem(PENDING_KEY, JSON.stringify({
              role: d.role || "superadmin",
              phone: d.phone,
              email_hint: d.email_hint || null,
              phone_hint: d.phone_hint || null,
              channels: d.channels || [],
              sms_ok: !!d.sms_ok,
              email_ok: !!d.email_ok,
              otp_demo: d.otp_demo || null,
              ctx: "login",
            }));
            // Keep real E.164 phone in query for verify; UI shows phone_hint from pending.
            const qsPhone = encodeURIComponent(d.phone || "");
            location.href = "verify-otp.html?ctx=login&phone="+qsPhone;
            return;
          }
          const session = mirrorUser(res.user);
          const meta = ROLES[session.role] || ROLES.bizowner;
          location.href = meta.dash;
          return;
        }
        const meta = ROLES.bizowner;
        setSession({ role: "bizowner", name: idField.value.split("@")[0] || meta.who, initials: meta.initials, who: meta.who });
        location.href = meta.dash;
      }catch(err){
        btn.disabled = false;
        btn.innerHTML = '<i data-lucide="log-in" style="width:15px;height:15px"></i> Ingia';
        if(window.lucide) lucide.createIcons();
        showFormError(form, err.message || "Login failed");
      }
    });
  }

  function initRegisterForm(){
    const form = document.querySelector("#registerForm");
    if(!form) return;
    form.addEventListener("submit", async (e)=>{
      e.preventDefault();
      const role = "bizowner";
      const required = form.querySelectorAll("[required]");
      let ok = true;
      required.forEach(f=>{
        const wrap = f.closest(".field"); if(!wrap) return;
        if(!f.value.trim()){ wrap.classList.add("has-error"); ok = false; } else wrap.classList.remove("has-error");
      });
      const pw = form.querySelector("[name='password']");
      const pw2 = form.querySelector("[name='password_confirm']");
      if(pw && pw2 && pw.value !== pw2.value){
        pw2.closest(".field").classList.add("has-error");
        const fe = pw2.closest(".field").querySelector(".field-error");
        if(fe) fe.textContent = "Password hazifanani";
        ok = false;
      }
      const terms = document.querySelector("#agreeTerms");
      if(terms && !terms.classList.contains("checked")){ ok = false; alert("Tafadhali kubali Vigezo na Masharti kuendelea."); }
      if(!ok) return;

      const phone = form.querySelector("[name='phone']").value;
      const btn = form.querySelector("button[type=submit]");
      setBusy(btn, "Inatuma…");

      try{
        if(apiReady()){
          const res = await dimariaApi.register({
            role,
            full_name: form.querySelector("[name='full_name']").value,
            business_name: (form.querySelector("[name='business_name']")||{}).value || "",
            phone,
            email: (form.querySelector("[name='email']")||{}).value || "",
            password: pw.value,
          });
          localStorage.setItem(PENDING_KEY, JSON.stringify({
            role,
            phone: res.data.phone,
            phone_hint: res.data.phone_hint || null,
            email_hint: res.data.email_hint || null,
            channels: res.data.channels || [],
            sms_ok: !!res.data.sms_ok,
            sms_skipped: !!res.data.sms_skipped,
            email_ok: !!res.data.email_ok,
            name: form.querySelector("[name='full_name']").value,
            otp_demo: res.data.otp_demo || null,
            ctx: "signup",
          }));
          if(!res.data.sms_ok && !res.data.email_ok){
            btn.disabled = false;
            btn.innerHTML = '<i data-lucide="user-plus" style="width:15px;height:15px"></i> Fungua Akaunti';
            if(window.lucide) lucide.createIcons();
            showFormError(form, "Akaunti imeundwa, lakini SMS na email hazikutumwa. Bonyeza Tuma tena kwenye ukurasa wa OTP au jaribu namba/email nyingine.");
            location.href = "verify-otp.html?ctx=signup&phone="+encodeURIComponent(res.data.phone);
            return;
          }
          location.href = "verify-otp.html?ctx=signup&phone="+encodeURIComponent(res.data.phone);
        } else {
          localStorage.setItem(PENDING_KEY, JSON.stringify({ role, phone, name: form.querySelector("[name='full_name']").value }));
          location.href = "verify-otp.html?ctx=signup&phone="+encodeURIComponent(phone);
        }
      }catch(err){
        btn.disabled = false;
        btn.innerHTML = '<i data-lucide="user-plus" style="width:15px;height:15px"></i> Jisajili';
        if(window.lucide) lucide.createIcons();
        showFormError(form, err.message || "Registration failed");
      }
    });
  }

  function initForgotForm(){
    const form = document.querySelector("#forgotForm");
    if(!form) return;
    form.addEventListener("submit", async (e)=>{
      e.preventDefault();
      const id = form.querySelector("[name='identifier']");
      if(!id.value.trim()){ id.closest(".field").classList.add("has-error"); return; }
      id.closest(".field").classList.remove("has-error");
      const btn = form.querySelector("button[type=submit]");
      setBusy(btn, "Inatuma…");
      try{
        if(apiReady()){
          const res = await dimariaApi.forgot({ identifier: id.value.trim() });
          const phone = (res.data && res.data.phone) || id.value.trim();
          if(res.data && res.data.otp_demo){
            localStorage.setItem("dimaria_otp_demo", res.data.otp_demo);
          }
          location.href = "verify-otp.html?ctx=reset&phone="+encodeURIComponent(phone);
        } else {
          location.href = "verify-otp.html?ctx=reset&phone="+encodeURIComponent(id.value);
        }
      }catch(err){
        btn.disabled = false;
        btn.innerHTML = 'Tuma OTP';
        showFormError(form, err.message || "Request failed");
      }
    });
  }

  function initOtpForm(){
    const form = document.querySelector("#otpForm");
    if(!form) return;
    const ctx = qs("ctx") || "signup";
    const pending = (()=>{ try{return JSON.parse(localStorage.getItem(PENDING_KEY)||"null");}catch(e){return null;} })();
    const lede = document.getElementById("otpLede");
    if(lede && (ctx === "login" || ctx === "signup" || ctx === "reset")){
      const phoneHint = (pending && pending.phone_hint) || qs("phone") || "namba yako";
      const emailHint = (pending && pending.email_hint) || null;
      const smsOk = pending ? (pending.sms_ok === true || (pending.channels||[]).includes("sms")) : false;
      const emailOk = pending ? (pending.email_ok === true || (pending.channels||[]).includes("email")) : false;
      const smsSkipped = pending ? !!pending.sms_skipped : false;
      if(ctx === "signup"){
        if(emailOk && (smsSkipped || !smsOk)){
          lede.innerHTML = 'Tumetuma msimbo kwa <b>email</b>' + (emailHint ? ' (<b>' + emailHint + '</b>)' : '')
            + '. Angalia inbox na <b>Spam</b>.';
        } else if(emailOk && smsOk){
          lede.innerHTML = 'Tumetuma msimbo kwa <b>email</b>' + (emailHint ? ' (<b>' + emailHint + '</b>)' : '')
            + ' na backup <b>SMS</b> (<b id="phoneShown">' + phoneHint + '</b>).';
        } else if(!emailOk && smsOk){
          lede.innerHTML = 'Email haikufanikiwa — tumetuma msimbo kwa <b>SMS</b> kwenda <b id="phoneShown">' + phoneHint + '</b>.';
        } else if(pending){
          lede.innerHTML = 'Hatukuweza kutuma OTP kwa email wala SMS. Bonyeza <b>Tuma tena msimbo</b>.';
        } else {
          lede.innerHTML = 'Tumetuma msimbo kwa <b>email</b> yako. Angalia inbox na Spam.';
        }
      } else if(smsOk && emailOk){
        lede.innerHTML = 'Tumetuma msimbo wa tarakimu 6 kwa <b>SMS</b> (<b id="phoneShown">' + phoneHint + '</b>) na <b>email</b>'
          + (emailHint ? ' (<b>' + emailHint + '</b>)' : '') + '. Angalia SMS, inbox, na spam.';
      } else if(smsOk && !emailOk){
        lede.innerHTML = 'Tumetuma msimbo kwa <b>SMS</b> kwenda <b id="phoneShown">' + phoneHint + '</b>'
          + (emailHint ? '. Email haikutumwa — tumia SMS au bonyeza Tuma tena.' : '. Angalia SMS yako.');
      } else if(!smsOk && emailOk){
        lede.innerHTML = 'Tumetuma msimbo kwa <b>email</b>' + (emailHint ? ' (<b>' + emailHint + '</b>)' : '')
          + '. SMS haikufanikiwa — angalia inbox/spam, au bonyeza Tuma tena.';
      } else if(pending){
        lede.innerHTML = 'Hatukuweza kutuma msimbo kwa SMS wala email kwa sasa. Bonyeza <b>Tuma tena msimbo</b> au angalia namba/email yako.';
      } else {
        lede.innerHTML = 'Tumetuma msimbo wa tarakimu 6. Angalia SMS au email yako (hata spam).';
      }
    }
    if(pending && pending.otp_demo){
      const hint = document.createElement("div");
      hint.style.cssText = "margin-bottom:12px;font-size:12.5px;font-weight:700;color:var(--accent);";
      hint.textContent = "Dev OTP: " + pending.otp_demo + " (also in storage/logs/otp.log)";
      form.prepend(hint);
    }
    form.addEventListener("submit", async (e)=>{
      e.preventDefault();
      const boxes = form.querySelectorAll(".otp-boxes input");
      const code = Array.from(boxes).map(b=>b.value).join("");
      if(code.length < boxes.length){
        boxes.forEach(b=>{ if(!b.value) b.style.borderColor = "var(--danger)"; });
        return;
      }
      const btn = form.querySelector("button[type=submit]");
      setBusy(btn, "Inathibitisha…");
      try{
        if(apiReady()){
          const purpose = ctx === "reset" ? "reset" : (ctx === "login" ? "login" : "signup");
          const phoneForVerify = (pending && pending.phone) || qs("phone") || "";
          const res = await dimariaApi.verifyOtp({
            phone: phoneForVerify,
            code,
            purpose,
          });
          if(ctx === "login"){
            const user = (res.data && res.data.user) || res.user;
            if(user){
              const session = mirrorUser(user);
              const meta = ROLES[session.role] || ROLES.superadmin;
              localStorage.removeItem(PENDING_KEY);
              location.href = meta.dash;
              return;
            }
          }
        }
        if(ctx === "reset"){ location.href = "reset-password.html?phone="+encodeURIComponent(qs("phone")||""); }
        else if(ctx === "login"){ location.href = "../super-admin.html"; }
        else{ location.href = "login.html?verified=1"; }
      }catch(err){
        btn.disabled = false;
        btn.innerHTML = 'Thibitisha';
        showFormError(form, err.message || "OTP failed");
      }
    });
  }

  function initResetForm(){
    const form = document.querySelector("#resetForm");
    if(!form) return;
    form.addEventListener("submit", async (e)=>{
      e.preventDefault();
      const pw = form.querySelector("[name='password']");
      const pw2 = form.querySelector("[name='password_confirm']");
      let ok = true;
      if(pw.value.length < 6){ pw.closest(".field").classList.add("has-error"); ok = false; } else pw.closest(".field").classList.remove("has-error");
      if(pw.value !== pw2.value){ pw2.closest(".field").classList.add("has-error"); ok = false; } else pw2.closest(".field").classList.remove("has-error");
      if(!ok) return;
      const btn = form.querySelector("button[type=submit]");
      setBusy(btn, "Inahifadhi…");
      try{
        if(apiReady()){
          await dimariaApi.reset({ password: pw.value });
        }
        location.href = "login.html?reset=1";
      }catch(err){
        btn.disabled = false;
        btn.innerHTML = 'Hifadhi Password';
        showFormError(form, err.message || "Reset failed");
      }
    });
  }

  function initDataModeSwitch(){
    // Live mode only  -  hide demo toggles
    document.body.setAttribute("data-mode", "empty");
    document.querySelectorAll(".data-mode-switch, .demo-only, [data-mode-switch]").forEach(el=>{
      el.style.display = "none";
    });
  }

  function ensureApiScript(cb){
    if(window.dimariaApi){ cb(); return; }
    const s = document.createElement("script");
    s.src = (document.currentScript && document.currentScript.src.includes("/auth/"))
      ? "../../assets/js/api.js"
      : (location.pathname.includes("/pages/") ? "../assets/js/api.js" : "assets/js/api.js");
    // Resolve relative to this file's typical include path from pages/*
    const guess = location.pathname.includes("/pages/auth/")
      ? "../../assets/js/api.js"
      : (location.pathname.includes("/pages/") ? "../assets/js/api.js" : "assets/js/api.js");
    s.src = guess;
    s.onload = cb;
    s.onerror = cb;
    document.head.appendChild(s);
  }

  document.addEventListener("DOMContentLoaded", ()=>{
    ensureApiScript(()=>{
      initRoleTabs();
      initInstallerField();
      initPasswordToggle();
      initCheckbox();
      initStrengthMeter();
      initSignupFields();
      initOtpBoxes();
      initResendTimer();
      initLoginForm();
      initRegisterForm();
      initForgotForm();
      initOtpForm();
      initResetForm();
      initProfileMenu();
      initDataModeSwitch();
    });
  });

  window.dimariaGuard = guard;
})();
