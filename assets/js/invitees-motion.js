/* Reveal-on-scroll + light landing polish */
(function () {
  function initReveals(root) {
    const scope = root || document;
    const nodes = scope.querySelectorAll(".inv-reveal, .inv-stagger");
    if (!nodes.length) return;
    if (!("IntersectionObserver" in window)) {
      nodes.forEach((el) => el.classList.add("is-in"));
      return;
    }
    const io = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (!entry.isIntersecting) return;
          entry.target.classList.add("is-in");
          io.unobserve(entry.target);
        });
      },
      { rootMargin: "0px 0px -8% 0px", threshold: 0.12 }
    );
    nodes.forEach((el) => io.observe(el));
  }

  function boot() {
    document.documentElement.classList.add("inv-motion-ready");
    initReveals(document);
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", boot);
  } else {
    boot();
  }

  window.inviteesMotionInit = initReveals;
})();
