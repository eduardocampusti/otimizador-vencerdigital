/* Otimizador VencerDigital — site de produto.
 * Base: modelo "Site de Produto" (© 2026 Enzo Barbatto — Sparo), adaptado.
 *
 * Partes:
 *   1. abertura e menu
 *   2. revelações e títulos que se montam letra por letra
 *   3. a palavra gigante cabe na largura da tela
 *   4. trocador de pilar: app, peças, textos e cor do "mundo" mudam juntos
 *   5. cartões: o ícone salta quando o cartão aparece
 *   6. monte sua otimização: toque e a tarefa cai no app; copiar o plano
 *   7. cena presa: a lista acende e a tela gira
 *   8. rolagem dinâmica: um laço suave escreve --h, --p e --e, move o letreiro,
 *      inclina com a velocidade, segue o mouse e enche a barra de progresso
 *
 * Regra de ouro: sem JavaScript ou com "reduzir movimento", a página já está
 * completa e parada. Tudo aqui só ANIMA o que já está visível.
 */
(() => {
  "use strict";

  const raiz = document.documentElement;
  const reduzido = matchMedia("(prefers-reduced-motion: reduce)").matches;
  const $ = (s, el = document) => el.querySelector(s);
  const $$ = (s, el = document) => [...el.querySelectorAll(s)];
  const limitar = (v, a, b) => Math.min(b, Math.max(a, v));

  /* ---------- 1. abertura e menu ---------- */
  let abriu = false;
  const abrir = () => { if (!abriu) { abriu = true; raiz.classList.add("pronto"); } };
  if (reduzido) abrir();
  else {
    const primeiro = $(".viajante .produto.ativo");
    if (primeiro && !primeiro.complete) primeiro.addEventListener("load", () => setTimeout(abrir, 300), { once: true });
    else setTimeout(abrir, 300);
    setTimeout(abrir, 2200);
  }

  const recado = $("#recado");
  let recadoTempo;
  function avisar(texto) {
    if (!recado) return;
    recado.textContent = texto;
    recado.classList.add("visivel");
    clearTimeout(recadoTempo);
    recadoTempo = setTimeout(() => recado.classList.remove("visivel"), 2600);
  }

  const menu = $(".menu");
  if (menu) {
    const aoRolarMenu = () => menu.classList.toggle("rolou", scrollY > 40);
    addEventListener("scroll", aoRolarMenu, { passive: true });
    aoRolarMenu();
  }

  /* ---------- 2. revelações e títulos letra por letra ---------- */
  $$("[data-revela][data-atraso]").forEach((el) => { el.style.transitionDelay = el.dataset.atraso + "ms"; });
  if (!reduzido) {
    $$("[data-letras]").forEach((el) => {
      el.setAttribute("aria-label", el.textContent.replace(/\s+/g, " ").trim());
      let i = 0;
      const quebrar = (no) => {
        [...no.childNodes].forEach((filho) => {
          if (filho.nodeType === 3) {
            const frag = document.createDocumentFragment();
            filho.textContent.split(/(\s+)/).forEach((pedaco) => {
              if (!pedaco) return;
              if (/^\s+$/.test(pedaco)) { frag.append(" "); return; }
              const palavra = document.createElement("span");
              palavra.className = "p";
              palavra.setAttribute("aria-hidden", "true");
              [...pedaco].forEach((ch) => {
                const l = document.createElement("span");
                l.className = "l";
                l.style.setProperty("--i", i++);
                l.textContent = ch;
                palavra.append(l);
              });
              frag.append(palavra);
            });
            filho.replaceWith(frag);
          } else if (filho.nodeType === 1) quebrar(filho);
        });
      };
      quebrar(el);
    });
  }
  const alvosRevela = $$("[data-revela], [data-letras]");
  if (reduzido || !("IntersectionObserver" in window)) alvosRevela.forEach((el) => el.classList.add("visto"));
  else {
    const obs = new IntersectionObserver((entradas) => {
      entradas.forEach((e) => { if (e.isIntersecting) { e.target.classList.add("visto"); obs.unobserve(e.target); } });
    }, { threshold: 0.2, rootMargin: "0px 0px -6% 0px" });
    alvosRevela.forEach((el) => obs.observe(el));
  }

  /* ---------- 3. a palavra gigante cabe na largura ---------- */
  const palavra = $(".palavra");
  const palavraTxt = $(".palavra-txt");
  function ajustarPalavra() {
    if (!palavra || !palavraTxt) return;
    palavra.style.fontSize = "100px";
    const largura = palavraTxt.offsetWidth;
    if (!largura) return;
    const alvo = innerWidth * (innerWidth <= 760 ? 0.95 : 0.9);
    palavra.style.fontSize = Math.min(360, (100 * alvo) / largura).toFixed(1) + "px";
  }
  ajustarPalavra();
  if (document.fonts?.ready) document.fonts.ready.then(ajustarPalavra);
  addEventListener("resize", ajustarPalavra);

  /* ---------- 4. trocador de pilar ---------- */
  const topo = $("#topo");
  const botoesVariante = $$(".trocador button");
  let automatico = null;

  function trocarVariante(v) {
    if (!topo || topo.dataset.variante === v) return;
    const anterior = topo.dataset.variante;
    $$(`.viajante .produto[data-v="${anterior}"]`).forEach((el) => {
      el.classList.add("saindo");
      setTimeout(() => el.classList.remove("saindo"), 760);
    });
    topo.dataset.variante = v;
    $$("[data-v]").forEach((el) => { if (!el.matches(".trocador button")) el.classList.toggle("ativo", el.dataset.v === v); });
    botoesVariante.forEach((b) => b.setAttribute("aria-pressed", String(b.dataset.v === v)));
    const botao = botoesVariante.find((b) => b.dataset.v === v);
    if (botao?.dataset.cor) raiz.style.setProperty("--mundo", botao.dataset.cor);
    if (botao?.dataset.corLuz) raiz.style.setProperty("--mundo-luz", botao.dataset.corLuz);
    resumoMonte();
  }
  const pararAutomatico = () => { clearInterval(automatico); automatico = null; };
  botoesVariante.forEach((b) => b.addEventListener("click", () => { pararAutomatico(); trocarVariante(b.dataset.v); }));
  if (!reduzido && botoesVariante.length > 1) {
    setTimeout(() => {
      automatico = setInterval(() => {
        if (scrollY > 60 || document.hidden) return;
        const ordem = botoesVariante.map((b) => b.dataset.v);
        trocarVariante(ordem[(ordem.indexOf(topo.dataset.variante) + 1) % ordem.length]);
      }, 4200);
    }, 2400);
  }

  /* ---------- 5. cartões: o ícone salta quando o cartão aparece ---------- */
  const cartoes = $$(".cartao");
  if (reduzido || !("IntersectionObserver" in window)) cartoes.forEach((c) => c.classList.add("chegou"));
  else {
    const obsCartao = new IntersectionObserver((entradas) => {
      entradas.forEach((e) => {
        if (!e.isIntersecting) return;
        const atraso = (cartoes.indexOf(e.target) % 4) * 110;
        setTimeout(() => e.target.classList.add("chegou"), atraso);
        obsCartao.unobserve(e.target);
      });
    }, { threshold: 0.35 });
    cartoes.forEach((c) => obsCartao.observe(c));
  }

  /* ---------- 6. monte sua otimização ---------- */
  const zona = $("#monte-zona");
  const monteProduto = $(".monte-produto");
  const monteTexto = $("#monte-texto");
  const montados = [];
  const LIMITE = 8;
  const base = () => botoesVariante.find((b) => b.getAttribute("aria-pressed") === "true")?.querySelector("span")?.textContent.trim()
    || monteTexto?.dataset.base || "";
  function resumoMonte() {
    if (!monteTexto) return;
    const nomes = [...new Set(montados)];
    monteTexto.textContent = nomes.length ? base() + " + " + nomes.join(" + ") : base() + ", só o básico";
  }
  if (zona) {
    $$(".opcoes button").forEach((b) => b.addEventListener("click", () => {
      if (montados.length >= LIMITE) { avisar("Já está cheio. Comece de novo pra trocar."); return; }
      const img = document.createElement("img");
      img.className = "caido";
      img.src = b.dataset.img;
      img.alt = "";
      img.style.left = (14 + Math.random() * 72).toFixed(1) + "%";
      img.style.top = (15 + Math.random() * 70).toFixed(1) + "%";
      img.style.setProperty("--r0", (Math.random() * 120 - 60).toFixed(0) + "deg");
      img.style.setProperty("--r1", (Math.random() * 50 - 25).toFixed(0) + "deg");
      img.style.zIndex = String(Math.round(parseFloat(img.style.top)));
      zona.append(img);
      montados.push(b.dataset.nome);
      resumoMonte();
      if (reduzido) { img.classList.add("pousou"); return; }
      requestAnimationFrame(() => requestAnimationFrame(() => img.classList.add("pousou")));
      setTimeout(() => {
        monteProduto.classList.remove("tremeu");
        void monteProduto.offsetWidth;
        monteProduto.classList.add("tremeu");
      }, 430);
    }));
    $("#monte-limpar")?.addEventListener("click", () => {
      $$(".caido", zona).forEach((img) => { img.classList.add("saiu"); setTimeout(() => img.remove(), 420); });
      montados.length = 0;
      resumoMonte();
    });
    $("#monte-guardar")?.addEventListener("click", async () => {
      const nomes = [...new Set(montados)];
      const plano = nomes.length ? base() + ": " + nomes.join(", ") : base() + " (só o básico)";
      const texto = "Meu plano no Otimizador VencerDigital — " + plano;
      try { await navigator.clipboard.writeText(texto); avisar("Plano copiado. É só colar nas suas notas."); }
      catch { avisar(texto); }
    });
  }

  /* ---------- 7. cena presa: a lista acende e a tela gira ---------- */
  if (!reduzido) {
    $$("[data-presa]").forEach((secao) => {
      const etapas = parseInt(secao.dataset.etapas || "0", 10);
      const itens = $$(".acende li", secao);
      secao.style.setProperty("--telas", secao.dataset.telas || "2.6");
      secao.setAttribute("data-etapa", "0");
      const atualizar = () => {
        const r = secao.getBoundingClientRect();
        const percurso = secao.offsetHeight - innerHeight;
        const prog = percurso > 0 ? limitar(-r.top / percurso, 0, 1) : 1;
        secao.style.setProperty("--progresso", prog.toFixed(4));
        const etapa = etapas ? limitar(Math.floor(prog * etapas + 0.35), 0, etapas) : 0;
        if (secao.dataset.etapa !== String(etapa)) {
          secao.dataset.etapa = String(etapa);
          itens.forEach((li, i) => li.classList.toggle("acesa", i < etapa));
        }
      };
      addEventListener("scroll", () => requestAnimationFrame(atualizar), { passive: true });
      addEventListener("resize", atualizar);
      atualizar();
    });
  }

  /* ---------- 9. download sempre na versão mais nova ----------
   * Duas fontes, vale a mais nova:
   *   - versao.json, ao lado do site: o script de lançamento do app atualiza este arquivo
   *     a cada versão publicada (e o push dispara o deploy automático na Hostinger);
   *   - o último Release do GitHub, lido ao vivo (cobre o caso de o versao.json atrasar).
   * Sem JavaScript, o botão já leva à página do último Release, que é sempre a versão atual. */
  const REPO = "eduardocampusti/otimizador-vencerdigital";
  const INSTALADOR = /^Instalar-Otimizador-VencerDigital-(\d+\.\d+\.\d+)\.exe$/;
  const maisNova = (a, b) => {
    const pa = a.split(".").map(Number), pb = b.split(".").map(Number);
    for (let i = 0; i < 3; i++) if ((pa[i] || 0) !== (pb[i] || 0)) return (pa[i] || 0) > (pb[i] || 0);
    return false;
  };
  let versaoAtual = null;
  function aplicarVersao(v) {
    if (!v || !/^\d+\.\d+\.\d+$/.test(v.versao || "") || !/^https:\/\/github\.com\//.test(v.url || "")) return;
    if (versaoAtual && !maisNova(v.versao, versaoAtual.versao)) return;
    versaoAtual = v;
    $$("[data-baixar]").forEach((a) => { a.href = v.url; });
    $$("[data-versao]").forEach((el) => { el.textContent = v.versao; });
    if (v.tamanho) $$("[data-tamanho]").forEach((el) => { el.textContent = Math.round(v.tamanho / 1e6) + " MB"; });
    if (v.data) $$("[data-data]").forEach((el) => { el.textContent = new Date(v.data).toLocaleDateString("pt-BR"); });
    if (v.sha256) $$("[data-sha]").forEach((el) => { el.textContent = v.sha256.toLowerCase().slice(0, 12) + "…"; el.title = v.sha256.toLowerCase(); });
    if (v.notas) $$("[data-notas]").forEach((el) => { el.textContent = v.notas; });
  }
  fetch("versao.json", { cache: "no-cache" })
    .then((r) => (r.ok ? r.json() : null)).then(aplicarVersao).catch(() => {});
  fetch(`https://api.github.com/repos/${REPO}/releases/latest`, { headers: { Accept: "application/vnd.github+json" } })
    .then((r) => (r.ok ? r.json() : null))
    .then((rel) => {
      const asset = (rel?.assets || []).find((a) => INSTALADOR.test(a.name));
      if (!asset) return;
      aplicarVersao({
        versao: asset.name.match(INSTALADOR)[1],
        url: asset.browser_download_url,
        tamanho: asset.size,
        data: rel.published_at,
        sha256: (asset.digest || "").replace(/^sha256:/, ""),
        notas: (rel.body || "").trim(),
      });
    })
    .catch(() => {});

  /* ---------- 8. rolagem dinâmica ---------- */
  if (reduzido) return;

  // posição na página sem contar transformações (evita que o efeito mude a própria medida)
  const topoNaPagina = (el) => { let y = 0, n = el; while (n) { y += n.offsetTop; n = n.offsetParent; } return y; };

  const alvosRola = $$("[data-rola]");
  const barra = $(".progresso i");
  const linhasFaixa = $$(".faixa-linha").map((el) => ({ el, trilho: $(".faixa-trilho", el), dir: parseFloat(el.dataset.dir || "1"), w: 0, off: 0 }));
  let medidas = [];
  let alturaTopo = innerHeight;
  let alturaDoc = document.documentElement.scrollHeight;

  function medirRola() {
    medidas = alvosRola.map((el) => ({ el, top: topoNaPagina(el), h: el.offsetHeight || 1, p: -1, e: -1 }));
    alturaTopo = topo ? topo.offsetHeight : innerHeight;
    alturaDoc = document.documentElement.scrollHeight;
    linhasFaixa.forEach((l) => { const t = l.trilho?.firstElementChild; l.w = t ? t.offsetWidth : 0; });
  }
  medirRola();
  addEventListener("resize", medirRola);
  addEventListener("load", medirRola);
  if (document.fonts?.ready) document.fonts.ready.then(medirRola);
  if ("ResizeObserver" in window) new ResizeObserver(() => medirRola()).observe(document.body);

  // mouse: alvo e valor suavizado (a janela do topo segue o cursor)
  let mxAlvo = 0, myAlvo = 0, mx = 0, my = 0;
  if (topo && matchMedia("(pointer: fine)").matches) {
    topo.addEventListener("pointermove", (e) => {
      const r = topo.getBoundingClientRect();
      mxAlvo = ((e.clientX - r.left) / r.width) * 2 - 1;
      myAlvo = ((e.clientY - r.top) / r.height) * 2 - 1;
    }, { passive: true });
    topo.addEventListener("pointerleave", () => { mxAlvo = 0; myAlvo = 0; });
  }

  let yLiso = scrollY, yAnterior = scrollY, inclinacao = 0, ultimo = performance.now();
  const escritos = new Map();
  const escrever = (el, nome, valor) => {
    const chave = nome;
    const mapa = escritos.get(el) || {};
    if (mapa[chave] !== undefined && Math.abs(mapa[chave] - valor) < 0.0004) return;
    mapa[chave] = valor; escritos.set(el, mapa);
    el.style.setProperty(nome, valor.toFixed(4));
  };

  function quadro(agora) {
    const dt = Math.min(64, agora - ultimo);
    ultimo = agora;
    const k = 1 - Math.pow(1 - 0.13, dt / 16.67);   // suavização (inércia) independente da taxa de quadros
    const yReal = scrollY;
    yLiso += (yReal - yLiso) * k;
    if (Math.abs(yReal - yLiso) < 0.05) yLiso = yReal;
    const velocidade = yLiso - yAnterior;
    yAnterior = yLiso;
    const vh = innerHeight;

    // topo: rolagem e mouse
    if (topo && yLiso < alturaTopo * 1.3) {
      escrever(topo, "--h", limitar(yLiso / (alturaTopo * 0.95), 0, 1));
      mx += (mxAlvo - mx) * k * 0.7;
      my += (myAlvo - my) * k * 0.7;
      escrever(topo, "--mx", mx);
      escrever(topo, "--my", my);
    }

    // cada elemento marcado: --p (passagem) e --e (entrada)
    for (const m of medidas) {
      const visto = yLiso + vh - m.top;
      if (visto < -240 || yLiso > m.top + m.h + 240) continue;
      escrever(m.el, "--p", limitar(visto / (vh + m.h), 0, 1));
      escrever(m.el, "--e", limitar(visto / Math.min(vh * 0.7, m.h * 0.9 + 1), 0, 1));
    }

    // letreiro: corre sozinho, acelera com a rolagem, inverte ao subir e inclina com a velocidade
    inclinacao += (limitar(velocidade * 0.35, -11, 11) - inclinacao) * 0.15;
    for (const l of linhasFaixa) {
      if (!l.w || !l.trilho) continue;
      l.off += l.dir * (0.6 * (dt / 16.67) + velocidade * 1.15);
      const x = -(((l.off % l.w) + l.w) % l.w);
      l.trilho.style.transform = `translate3d(${x.toFixed(1)}px,0,0)`;
      l.el.style.transform = `skewX(${(-inclinacao * l.dir).toFixed(2)}deg)`;
    }

    // barra de progresso
    if (barra) barra.style.transform = `scaleX(${limitar(yReal / Math.max(1, alturaDoc - vh), 0, 1).toFixed(4)})`;

    requestAnimationFrame(quadro);
  }
  requestAnimationFrame(quadro);
})();
