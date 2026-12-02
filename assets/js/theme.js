(function(){
  const THEMES = ["invitees","serengeti","usiku","anga","zanzibar"];
  const saved = localStorage.getItem("dimaria-theme") || "invitees";
  document.documentElement.setAttribute("data-theme", THEMES.includes(saved) ? saved : "invitees");

  function applyDots(){
    document.querySelectorAll(".theme-dot").forEach(d=>{
      d.classList.toggle("active", d.dataset.t === document.documentElement.getAttribute("data-theme"));
    });
  }

  function setTheme(t){
    document.documentElement.setAttribute("data-theme", t);
    localStorage.setItem("dimaria-theme", t);
    applyDots();
    window.dispatchEvent(new CustomEvent("dimaria-theme-change", { detail: t }));
  }

  document.addEventListener("DOMContentLoaded", ()=>{
    applyDots();
    document.querySelectorAll(".theme-dot").forEach(d=>{
      d.addEventListener("click", ()=> setTheme(d.dataset.t));
    });
    if(window.lucide) lucide.createIcons();
  });

  window.dimariaSetTheme = setTheme;
})();
