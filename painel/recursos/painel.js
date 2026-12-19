// Painel do Otimizador — F3. Só conforto: o servidor confere tudo (CSRF, permissões, versão, confirmações).
(() => {
  "use strict";
  // Aviso discreto pouco antes da saída por inatividade (2 h). Nunca renova a sessão sozinho.
  const DUAS_HORAS = 2 * 60 * 60 * 1000, AVISO = 5 * 60 * 1000;
  if (document.querySelector(".quem")) {
    setTimeout(() => {
      const p = document.createElement("p");
      p.className = "aviso aviso-aviso"; p.setAttribute("role", "status");
      p.textContent = "Por segurança, a sessão termina em 5 minutos sem uso. Salve o que estiver escrevendo.";
      document.getElementById("conteudo")?.prepend(p);
    }, DUAS_HORAS - AVISO);
  }
  // [F4] Filtros recolhíveis no celular: fechados ao abrir a página (o resumo mostra os filtros ativos).
  const celular = window.matchMedia("(max-width: 600px)");
  document.querySelectorAll("details[data-recolher-celular]").forEach((d) => {
    if (celular.matches) d.open = false;
    celular.addEventListener("change", (e) => { if (!e.matches) d.open = true; });
    d.addEventListener("toggle", () => { if (!celular.matches && !d.open) d.open = true; });   // tela larga: sempre aberto
  });
  // Evita envio duplo (clique repetido) dos formulários de ação.
  document.addEventListener("submit", (e) => {
    const f = e.target;
    if (!(f instanceof HTMLFormElement) || f.method.toLowerCase() !== "post") return;
    if (f.dataset.enviado) { e.preventDefault(); return; }
    f.dataset.enviado = "1";
    setTimeout(() => { delete f.dataset.enviado; }, 4000);
  });
})();
