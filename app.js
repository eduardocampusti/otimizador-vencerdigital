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
  const abrir = () => {
    if (!abriu) {
      abriu = true;
      raiz.classList.add("pronto");
      if (reduzido || scrollY > 20) raiz.classList.add("aberto");
      else setTimeout(() => raiz.classList.add("aberto"), 1350);
    }
  };
  if (reduzido) abrir();
  else {
    const primeiro = $(".viajante .produto.ativo");
    if (primeiro && !primeiro.complete) primeiro.addEventListener("load", () => requestAnimationFrame(abrir), { once: true });
    else requestAnimationFrame(abrir);
    setTimeout(abrir, 900);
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
  const linksMenu = $$(".menu-links a");
  const linksMenuMobile = $$(".menu-mobile-lista a");
  const todosLinksNav = [...linksMenu, ...linksMenuMobile];
  if (menu) {
    const hrefsSecoes = [...new Set(
      todosLinksNav
        .map((a) => a.getAttribute("href"))
        .filter((h) => h && h.startsWith("#"))
    )];
    const secoesMenu = hrefsSecoes
      .map((href) => ({ href, el: $(href) }))
      .filter((s) => s.el);
    let pendente = false, anteriorHref;
    const atualizarMenu = () => {
      pendente = false;
      const leitura = innerHeight * .32;
      const atualHref = secoesMenu.find(({ el }) => {
        const r = el.getBoundingClientRect();
        return r.top <= leitura && r.bottom > leitura;
      })?.href || (scrollY < 80 ? "#topo" : null);
      menu.classList.toggle("rolou", scrollY > 40);
      if (atualHref === anteriorHref) return;
      anteriorHref = atualHref;
      for (const a of todosLinksNav) {
        const ativo = Boolean(atualHref && a.getAttribute("href") === atualHref);
        a.classList.toggle("ativo", ativo);
        if (ativo) a.setAttribute("aria-current", "location");
        else a.removeAttribute("aria-current");
      }
    };
    const agendarMenu = () => {
      if (!pendente) requestAnimationFrame(atualizarMenu);
      pendente = true;
    };
    for (const evento of ["scroll", "resize", "load", "pageshow", "hashchange"])
      addEventListener(evento, agendarMenu, { passive: true });
    if ("ResizeObserver" in window) new ResizeObserver(agendarMenu).observe(document.body);
    agendarMenu();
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

  /* ---------- 3. a palavra decorativa cabe na largura e respeita a nova escala (Etapa 2) ---------- */
  const palavra = $(".palavra");
  const palavraTxt = $(".palavra-txt");
  function ajustarPalavra() {
    if (!palavra || !palavraTxt) return;
    palavra.style.fontSize = "100px";
    const largura = palavraTxt.offsetWidth;
    if (!largura) return;
    const w = innerWidth;
    const h = innerHeight;
    const fatorLargura = w <= 760 ? 0.88 : w <= 1119 ? 0.78 : 0.70;
    const porLargura = (100 * w * fatorLargura) / largura;
    const porAltura = w <= 760 ? 64 : w <= 1119 ? h * 0.11 : h * 0.155;
    const minPx = w <= 760 ? 30 : w <= 1119 ? 72 : 100;
    const maxPx = w <= 760 ? 64 : w <= 1119 ? 100 : 144;
    const alvo = w <= 760
      ? Math.max(minPx, Math.min(maxPx, porLargura))
      : Math.max(minPx, Math.min(maxPx, porLargura, porAltura));
    palavra.style.fontSize = Math.min(alvo, porLargura).toFixed(1) + "px";
  }
  ajustarPalavra();
  if (document.fonts?.ready) document.fonts.ready.then(ajustarPalavra);
  addEventListener("resize", ajustarPalavra);

  /* ---------- 4. trocador de pilar + controlador único do indicador de progresso (Etapa 3) ---------- */
  const topo = $("#topo");
  const vaga = $("#vaga");
  const topoTexto = $(".topo-texto");
  const topoLado = $(".topo-lado");
  const trocador = $(".trocador");
  const botoesVariante = $$(".trocador button");
  const INTERVALO_AUTO = 4600;
  const ATRASO_INICIAL = 2600;
  const movimento = matchMedia("(prefers-reduced-motion: no-preference)");
  const apontadorFino = matchMedia("(any-pointer: fine) and (any-hover: hover)");
  const podeApontar = e => apontadorFino.matches && e.pointerType === "mouse";
  const pausasAtivas = new Set();
  let ultimoInputTeclado = false;
  let autoTimer = null;
  let inicioCicloMs = 0;
  let duracaoCicloMs = INTERVALO_AUTO;
  let restanteCicloMs = INTERVALO_AUTO;
  let animBarraProgresso = null;
  let barraProgressoAtiva = null;
  const saidas = new WeakMap();
  let aoTrocarVariante = null;
  let sincronizarPausaRodape = null;

  addEventListener("keydown", (e) => {
    if (e.key === "Tab" || e.key.startsWith("Arrow") || e.key === "Enter" || e.key === " ") {
      ultimoInputTeclado = true;
    }
  }, true);
  addEventListener("pointerdown", () => {
    ultimoInputTeclado = false;
  }, { passive: true, capture: true });

  const focoPorTeclado = (alvo) => {
    if (alvo && typeof alvo.matches === "function") {
      try {
        if (alvo.matches(":focus-visible")) return true;
      } catch {}
    }
    return ultimoInputTeclado;
  };

  const heroVisivel = () => {
    if (!topo || document.hidden || pausasAtivas.has("viagem")) return false;
    const r = topo.getBoundingClientRect();
    return r.bottom > Math.min(innerHeight * 0.35, 160);
  };

  const sincronizarAcessibilidadePilar = (v) => {
    $$("#topo .variante-texto").forEach((el) => {
      const ativo = el.dataset.v === v;
      el.setAttribute("aria-hidden", String(!ativo));
      el.inert = !ativo;
    });
    $$(".viajante .produto, #monte .monte-produto img[data-v]").forEach((el) => {
      const ativo = el.dataset.v === v;
      if (ativo) el.removeAttribute("aria-hidden");
      else el.setAttribute("aria-hidden", "true");
    });
  };

  const limparAnimacaoBarra = () => {
    if (animBarraProgresso) {
      animBarraProgresso.cancel();
      animBarraProgresso = null;
    }
    if (barraProgressoAtiva) {
      barraProgressoAtiva.style.transform = "scaleX(0)";
      barraProgressoAtiva = null;
    }
    $$(".trocador-progresso i").forEach((el) => { el.style.transform = "scaleX(0)"; });
  };

  const obterBarraAtiva = () => {
    const btn = botoesVariante.find((b) => b.dataset.v === topo?.dataset.variante);
    return btn?.querySelector(".trocador-progresso i") || null;
  };

  const pararTimer = () => {
    if (autoTimer !== null) {
      clearTimeout(autoTimer);
      autoTimer = null;
    }
  };

  const iniciarBarraProgresso = (duracaoMs, fracaoInicial = 0) => {
    limparAnimacaoBarra();
    if (!movimento.matches || botoesVariante.length < 2) return;
    const barraEl = obterBarraAtiva();
    if (!barraEl) return;
    barraProgressoAtiva = barraEl;
    const f = limitar(fracaoInicial, 0, 1);
    if (typeof barraEl.animate === "function") {
      animBarraProgresso = barraEl.animate(
        [{ transform: "scaleX(0)" }, { transform: "scaleX(1)" }],
        { duration: Math.max(100, duracaoMs), easing: "linear", fill: "forwards" }
      );
      animBarraProgresso.currentTime = f * duracaoMs;
      if (pausasAtivas.size > 0) animBarraProgresso.pause();
    } else {
      barraEl.style.transform = `scaleX(${f.toFixed(4)})`;
    }
  };

  const agendarAutomatico = (duracao = INTERVALO_AUTO, { retomar = false } = {}) => {
    pararTimer();
    if (!movimento.matches || botoesVariante.length < 2) {
      limparAnimacaoBarra();
      return;
    }
    if (!retomar) {
      duracaoCicloMs = duracao;
      restanteCicloMs = duracao;
    }
    if (pausasAtivas.size > 0) {
      if (!retomar) iniciarBarraProgresso(duracaoCicloMs, 0);
      else animBarraProgresso?.pause();
      return;
    }
    const atrasoEfetivo = Math.max(60, restanteCicloMs);
    const tempoAlvo = Math.max(0, duracaoCicloMs - atrasoEfetivo);
    const fracao = duracaoCicloMs > 0 ? limitar(tempoAlvo / duracaoCicloMs, 0, 1) : 0;
    if (
      retomar &&
      animBarraProgresso &&
      barraProgressoAtiva === obterBarraAtiva() &&
      animBarraProgresso.playState !== "idle"
    ) {
      animBarraProgresso.currentTime = tempoAlvo;
      animBarraProgresso.play();
    } else {
      iniciarBarraProgresso(duracaoCicloMs, fracao);
    }
    inicioCicloMs = performance.now();
    autoTimer = setTimeout(() => {
      autoTimer = null;
      if (!movimento.matches || pausasAtivas.size > 0) return;
      if (heroVisivel()) {
        const ordem = botoesVariante.map((b) => b.dataset.v);
        trocarVariante(ordem[(ordem.indexOf(topo.dataset.variante) + 1) % ordem.length]);
      }
      agendarAutomatico(INTERVALO_AUTO);
    }, atrasoEfetivo);
  };

  const pausarArea = (id) => {
    const estavaAtivo = pausasAtivas.size === 0 && autoTimer !== null;
    pausasAtivas.add(id);
    if (estavaAtivo) {
      const tempoAnim = animBarraProgresso?.currentTime;
      if (typeof tempoAnim === "number" && Number.isFinite(tempoAnim) && duracaoCicloMs > 0) {
        restanteCicloMs = Math.max(60, duracaoCicloMs - tempoAnim);
      } else {
        const decorrido = Math.max(0, performance.now() - inicioCicloMs);
        restanteCicloMs = Math.max(60, restanteCicloMs - decorrido);
      }
    }
    pararTimer();
    animBarraProgresso?.pause();
  };

  const retomarArea = (id) => {
    if (!pausasAtivas.delete(id)) return;
    if (pausasAtivas.size === 0) agendarAutomatico(duracaoCicloMs, { retomar: true });
  };

  if (topo) {
    topo.__carrosselEstado = () => ({
      pilar: topo.dataset.variante || null,
      pausadoManual: pausasAtivas.has("manual"),
      motivosPausa: [...pausasAtivas],
      restanteMs: Math.round(restanteCicloMs),
      duracaoMs: duracaoCicloMs,
      ativo: autoTimer !== null,
    });
  }

  function trocarVariante(v) {
    if (!topo || topo.dataset.variante === v) return;
    // Uma volta rápida ao pilar em saída não pode apagar a janela em trânsito.
    $$(".viajante .produto").forEach((el) => {
      if (el.dataset.v === v) {
        clearTimeout(saidas.get(el));
        el.classList.remove("saindo");
      } else if (el.classList.contains("ativo")) {
        el.classList.add("saindo");
        saidas.set(el, setTimeout(() => el.classList.remove("saindo"), 760));
      }
    });
    topo.dataset.variante = v;
    $$("[data-v]").forEach((el) => { if (!el.matches(".trocador button")) el.classList.toggle("ativo", el.dataset.v === v); });
    botoesVariante.forEach((b) => {
      const ativo = b.dataset.v === v;
      b.setAttribute("aria-pressed", String(ativo));
      if (b.dataset.acentoPilar) b.style.setProperty("--pilar-borda", b.dataset.acentoPilar);
    });
    sincronizarAcessibilidadePilar(v);
    const botao = botoesVariante.find((b) => b.dataset.v === v);
    if (botao?.dataset.cor) raiz.style.setProperty("--mundo", botao.dataset.cor);
    if (botao?.dataset.corLuz) raiz.style.setProperty("--mundo-luz", botao.dataset.corLuz);
    resumoMonte();
    aoTrocarVariante?.();
  }
  botoesVariante.forEach((b) => {
    if (b.dataset.acentoPilar) b.style.setProperty("--pilar-borda", b.dataset.acentoPilar);
  });
  if (topo) sincronizarAcessibilidadePilar(topo.dataset.variante || "1");

  const vincularPausa = (el, id, observarFoco = true) => {
    if (!el) return;
    const hover = id + ":hover";
    const entrar = e => {
      if (podeApontar(e) && !pausasAtivas.has(hover)) pausarArea(hover);
    };
    el.addEventListener("pointerenter", entrar);
    // O mouse pode voltar dentro da mesma área após um toque.
    el.addEventListener("pointermove", entrar, { passive: true });
    el.addEventListener("pointerleave", e => {
      if (e.pointerType === "mouse") retomarArea(hover);
    });
    if (observarFoco) {
      el.addEventListener("focusin", (e) => {
        if (focoPorTeclado(e.target)) pausarArea(id + ":focus");
      });
      el.addEventListener("focusout", (e) => {
        if (!el.contains(e.relatedTarget)) retomarArea(id + ":focus");
      });
    }
  };
  vincularPausa(vaga, "janela", false);
  // Vincula hover/foco exclusivamente em .trocador para isolar o botão .pausa-topo.
  vincularPausa(trocador, "miniaturas", true);
  vincularPausa(topoTexto, "textos", true);

  document.addEventListener("visibilitychange", () => {
    if (document.hidden) pausarArea("visibilidade");
    else retomarArea("visibilidade");
  });
  movimento.addEventListener("change", () => {
    if (movimento.matches) retomarArea("reducao");
    else {
      pausarArea("reducao");
      limparAnimacaoBarra();
    }
  });

  // A pausa manual é independente de foco, hover e escolha de pilar.
  const pausa = $(".pausa-topo");
  if (pausa) {
    const exibirPausa = () => { pausa.hidden = !movimento.matches; };
    exibirPausa();
    movimento.addEventListener("change", exibirPausa);
    pausa.addEventListener("click", () => {
      const pausado = topo.classList.toggle("pausado");
      if (pausado) pausarArea("manual");
      else retomarArea("manual");
      pausa.title = pausado ? "Retomar animações automáticas" : "Pausar animações automáticas";
      pausa.setAttribute("aria-label", pausa.title);
      pausa.setAttribute("aria-pressed", String(pausado));
      sincronizarPausaRodape?.(pausado);
    });
  }

  const selecionarPilarPeloUsuario = (v) => {
    trocarVariante(v);
    // Reinicia o ciclo da nova miniatura sem reativar uma apresentação pausada manualmente.
    if (pausasAtivas.has("manual")) {
      duracaoCicloMs = INTERVALO_AUTO;
      restanteCicloMs = INTERVALO_AUTO;
      limparAnimacaoBarra();
      return;
    }
    agendarAutomatico(INTERVALO_AUTO);
  };

  botoesVariante.forEach((b, idx) => {
    b.addEventListener("click", () => {
      selecionarPilarPeloUsuario(b.dataset.v);
    });
    b.addEventListener("keydown", (e) => {
      if (e.key === "ArrowRight" || e.key === "ArrowLeft") {
        e.preventDefault();
        const prox = botoesVariante[(idx + (e.key === "ArrowRight" ? 1 : -1) + botoesVariante.length) % botoesVariante.length];
        if (!prox) return;
        ultimoInputTeclado = true;
        prox.focus();
        selecionarPilarPeloUsuario(prox.dataset.v);
      }
    });
  });
  if (topo && "IntersectionObserver" in window) {
    new IntersectionObserver((entradas) => {
      const visivel = entradas.some((e) => e.isIntersecting);
      topo.classList.toggle("fora-tela", !visivel);
    }, { rootMargin: "80px 0px" }).observe(topo);
  }

  // Pré-carregamento educado das capturas inativas dos pilares após o boot inicial (evita disputar banda com o LCP)
  const aquecerPilares = () => {
    $$(".viajante .produto[loading=\"lazy\"]").forEach((im) => {
      im.loading = "eager";
    });
  };
  if (trocador) {
    trocador.addEventListener("pointerenter", aquecerPilares, { once: true, passive: true });
    trocador.addEventListener("focusin", aquecerPilares, { once: true });
  }
  if (!reduzido) setTimeout(aquecerPilares, 2000);

  if (document.hidden) pausasAtivas.add("visibilidade");
  if (!movimento.matches) pausasAtivas.add("reducao");
  agendarAutomatico(ATRASO_INICIAL + INTERVALO_AUTO);

  /* ---------- 5. cartões (#linha): entrada coordenada + interação independente por card (Etapa 3) ---------- */
  const gradeCartoes = $(".cartoes");
  const cartoes = $$(".cartao");
  cartoes.forEach((c, idx) => { c.style.setProperty("--cartao-atraso", (idx * 45) + "ms"); });
  if (reduzido || !("IntersectionObserver" in window)) {
    cartoes.forEach((c) => c.classList.add("chegou", "pronto-card"));
  } else if (gradeCartoes && cartoes.length) {
    let revelouCartoes = false;
    const revelarCartoes = () => {
      if (revelouCartoes) return;
      revelouCartoes = true;
      cartoes.forEach((c, idx) => {
        c.classList.add("chegou");
        setTimeout(() => c.classList.add("pronto-card"), 440 + idx * 45);
      });
    };
    const obsCartoes = new IntersectionObserver((entradas) => {
      if (entradas.some((e) => e.isIntersecting)) {
        revelarCartoes();
        obsCartoes.disconnect();
      }
    }, { threshold: 0.08, rootMargin: "0px 0px -4% 0px" });
    obsCartoes.observe(gradeCartoes);
  }

  // Interação sutil, independente e sob demanda em cada card (somente ponteiro fino/mouse; zero leitura de layout no pointermove)
  if (gradeCartoes && cartoes.length && !reduzido) {
    let cardAtivo = null;
    let cardRect = null;
    let cardRaf = 0;
    let cardAlvo = null;

    const limparCard = (card) => {
      if (!card) return;
      card.classList.remove("em-hover");
      card.style.setProperty("--c-lift", "0px");
      card.style.setProperty("--c-rx", "0deg");
      card.style.setProperty("--c-ry", "0deg");
      card.style.setProperty("--c-luz", "0");
      card.style.setProperty("--ic-x", "0px");
      card.style.setProperty("--ic-y", "0px");
    };

    const aplicarQuadroCard = () => {
      cardRaf = 0;
      if (!cardAtivo || !cardAlvo) return;
      const { nx, ny, px, py } = cardAlvo;
      cardAtivo.style.setProperty("--cx", px.toFixed(1) + "%");
      cardAtivo.style.setProperty("--cy", py.toFixed(1) + "%");
      cardAtivo.style.setProperty("--c-luz", "1");
      cardAtivo.style.setProperty("--c-lift", "-5px");
      cardAtivo.style.setProperty("--c-rx", (-ny * 1.15).toFixed(3) + "deg");
      cardAtivo.style.setProperty("--c-ry", (nx * 1.15).toFixed(3) + "deg");
      cardAtivo.style.setProperty("--ic-x", (nx * 3.5).toFixed(2) + "px");
      cardAtivo.style.setProperty("--ic-y", (-6 + ny * 2).toFixed(2) + "px");
      cardAlvo = null;
    };

    const soltarCard = () => {
      if (cardRaf) { cancelAnimationFrame(cardRaf); cardRaf = 0; }
      cardAlvo = null;
      if (cardAtivo) {
        limparCard(cardAtivo);
        cardAtivo = null;
        cardRect = null;
      }
    };

    cartoes.forEach((card) => {
      card.addEventListener("pointerenter", (e) => {
        if (!podeApontar(e) || !movimento.matches || document.hidden) return;
        if (cardAtivo && cardAtivo !== card) limparCard(cardAtivo);
        cardAtivo = card;
        cardRect = card.getBoundingClientRect();
        card.classList.add("em-hover");
        card.style.setProperty("--c-lift", "-5px");
        card.style.setProperty("--c-luz", "1");
        card.style.setProperty("--ic-y", "-6px");
      });
      card.addEventListener("pointermove", (e) => {
        if (!podeApontar(e) || !movimento.matches || cardAtivo !== card || !cardRect) return;
        const px = limitar(((e.clientX - cardRect.left) / (cardRect.width || 1)) * 100, 0, 100);
        const py = limitar(((e.clientY - cardRect.top) / (cardRect.height || 1)) * 100, 0, 100);
        const nx = limitar((px / 50) - 1, -1, 1);
        const ny = limitar((py / 50) - 1, -1, 1);
        cardAlvo = { nx, ny, px, py };
        if (!cardRaf) cardRaf = requestAnimationFrame(aplicarQuadroCard);
      }, { passive: true });
      card.addEventListener("pointerleave", (e) => {
        if (e.pointerType === "mouse" && cardAtivo === card) soltarCard();
      });
    });
    addEventListener("scroll", soltarCard, { passive: true });
    addEventListener("blur", soltarCard);
    document.addEventListener("visibilitychange", () => { if (document.hidden) soltarCard(); });
    addEventListener("pointerdown", (e) => { if (!podeApontar(e)) soltarCard(); }, { passive: true, capture: true });
  }

  /* ---------- 6. monte sua otimização ---------- */
  const zona = $("#monte-zona");
  const monteProduto = $(".monte-produto");
  const monteTexto = $("#monte-texto");
  const botoesOpcoes = $$("#monte .opcoes button");
  const selecoes = [];
  const estadoOpcoes = new Map();
  let shakeTimer = null;
  const base = () => botoesVariante.find((b) => b.getAttribute("aria-pressed") === "true")?.querySelector(".trocador-nome")?.textContent.trim()
    || monteTexto?.dataset.base || "Desempenho";
  let resumoAnimTimer = null;
  function resumoMonte() {
    if (!monteTexto) return;
    const nomes = selecoes.map((b) => b.dataset.nome).filter(Boolean);
    const novoTexto = nomes.length ? base() + " + " + nomes.join(" + ") : base() + ", só o básico";
    if (monteTexto.textContent === novoTexto) return;
    monteTexto.textContent = novoTexto;
    if (!reduzido && movimento.matches) {
      monteTexto.classList.remove("atualizou");
      void monteTexto.offsetWidth;
      monteTexto.classList.add("atualizou");
      clearTimeout(resumoAnimTimer);
      resumoAnimTimer = setTimeout(() => monteTexto.classList.remove("atualizou"), 280);
    }
  }
  const sincronizarBotaoOpcao = (b, ativo) => {
    b.setAttribute("aria-pressed", String(ativo));
  };
  const cancelarTimersItem = (item) => {
    if (!item) return;
    if (item.raf1) cancelAnimationFrame(item.raf1);
    if (item.raf2) cancelAnimationFrame(item.raf2);
  };
  const retirarPeca = (b, { imediato = false } = {}) => {
    const item = estadoOpcoes.get(b);
    if (!item) return;
    estadoOpcoes.delete(b);
    cancelarTimersItem(item);
    const { img } = item;
    if (imediato || reduzido) {
      img.remove();
      return;
    }
    img.classList.remove("pousou");
    img.classList.add("saiu");
    setTimeout(() => img.remove(), 420);
  };
  resumoMonte();
  if (zona) {
    // Quatro faixas independentes dentro de #monte-zona com variação controlada:
    // mesmo no pior caso de deslocamento e rotação (±7,5°), as peças não se sobrepõem
    // e permanecem integralmente dentro da área de animação.
    const posicoes = [
      { left: 12.5, top: 46, rot: -5 },
      { left: 37.5, top: 54, rot: 5 },
      { left: 62.5, top: 46, rot: -4 },
      { left: 87.5, top: 54, rot: 5 },
    ];
    botoesOpcoes.forEach((b, idx) => {
      sincronizarBotaoOpcao(b, false);
      b.addEventListener("click", () => {
        const posIdx = selecoes.indexOf(b);
        if (posIdx !== -1) {
          selecoes.splice(posIdx, 1);
          sincronizarBotaoOpcao(b, false);
          retirarPeca(b);
          resumoMonte();
          return;
        }

        const slot = posicoes[idx % posicoes.length];
        const left = (slot.left + (Math.random() * 5 - 2.5)).toFixed(1);
        const top = (slot.top + (Math.random() * 7 - 3.5)).toFixed(1);
        const img = document.createElement("img");
        img.className = "caido";
        img.src = b.dataset.img;
        img.dataset.acao = b.dataset.nome || "";
        img.alt = "";
        img.style.left = left + "%";
        img.style.top = top + "%";
        img.style.setProperty("--r0", (slot.rot * 3 + (Math.random() * 20 - 10)).toFixed(0) + "deg");
        img.style.setProperty("--r1", (slot.rot + (Math.random() * 5 - 2.5)).toFixed(1) + "deg");
        img.style.zIndex = String(10 + idx);
        zona.append(img);

        const item = { img, raf1: 0, raf2: 0 };
        selecoes.push(b);
        estadoOpcoes.set(b, item);
        sincronizarBotaoOpcao(b, true);
        resumoMonte();

        if (reduzido) {
          img.classList.add("pousou");
          return;
        }
        item.raf1 = requestAnimationFrame(() => {
          item.raf1 = 0;
          item.raf2 = requestAnimationFrame(() => {
            item.raf2 = 0;
            if (estadoOpcoes.get(b) === item) img.classList.add("pousou");
          });
        });
        clearTimeout(shakeTimer);
        shakeTimer = setTimeout(() => {
          shakeTimer = null;
          if (!selecoes.length || !monteProduto) return;
          monteProduto.classList.remove("tremeu");
          void monteProduto.offsetWidth;
          monteProduto.classList.add("tremeu");
        }, 430);
      });
    });
    $("#monte-limpar")?.addEventListener("click", () => {
      clearTimeout(shakeTimer);
      shakeTimer = null;
      monteProduto?.classList.remove("tremeu");
      const ativas = selecoes.splice(0, selecoes.length);
      ativas.forEach((b) => {
        sincronizarBotaoOpcao(b, false);
        retirarPeca(b);
      });
      resumoMonte();
    });
    $("#monte-guardar")?.addEventListener("click", async () => {
      const nomes = selecoes.map((b) => b.dataset.nome).filter(Boolean);
      const plano = nomes.length ? base() + ": " + nomes.join(", ") : base() + " (só o básico)";
      const texto = "Meu plano no Otimizador VencerDigital — " + plano;
      try {
        await navigator.clipboard.writeText(texto);
        avisar("Plano copiado para a área de transferência.");
      } catch {
        avisar("Não foi possível copiar automaticamente. Plano: " + plano);
      }
    });
  }

  /* 9. O módulo versao-publica.js centraliza e valida a política de distribuição. */
  const definirVisibilidade = (sel, visivel) => {
    $$(sel).forEach((el) => { el.hidden = !visivel; });
  };
  let versaoAtual = null;
  function renderizarVersao(v) {
    const textoCanal = v.prerelease === true ? " · pré-lançamento no GitHub (aprovado)" : "";
    $$("[data-meta-canal]").forEach((el) => { el.textContent = textoCanal; });
    definirVisibilidade("[data-meta-canal]", Boolean(textoCanal));

    const textoTamanho = v.tamanho ? (v.tamanho / 1e6).toFixed(1).replace(".", ",") + " MB" : "";
    $$("[data-tamanho]").forEach((el) => { el.textContent = textoTamanho; });
    definirVisibilidade("[data-meta-tamanho]", Boolean(textoTamanho));

    $$("[data-data]").forEach((el) => { el.textContent = v.data; });
    definirVisibilidade("[data-meta-data]", Boolean(v.data));

    $$("[data-sha]").forEach((el) => {
      if (v.sha256) {
        el.textContent = v.sha256.slice(0, 12) + "…";
        el.title = v.sha256;
      } else {
        el.textContent = "";
        el.removeAttribute("title");
      }
    });
    $$("[data-sha-completo]").forEach((el) => {
      el.textContent = v.sha256 || "";
    });
    definirVisibilidade("[data-meta-sha]", Boolean(v.sha256));
    if (!v.sha256) {
      const shaBox = $("#sha-completo-box");
      if (shaBox) shaBox.hidden = true;
    }

    $$("[data-notas]").forEach((el) => { el.textContent = v.notas; });
    definirVisibilidade("[data-meta-notas]", Boolean(v.notas));

    definirVisibilidade("[data-fecho-versao]", true);
  }
  window.OtzVersaoPublica?.then(v => {
    if (!v) return;
    versaoAtual = v;
    renderizarVersao(v);
  });

  /* ---------- 10. rodapé institucional: ano dinâmico, voltar ao topo e assinatura animada contínua (Etapa 3.1) ---------- */
  $$("[data-ano]").forEach((el) => { el.textContent = String(new Date().getFullYear()); });
  $(".voltar-topo")?.addEventListener("click", () => {
    window.scrollTo({ top: 0, behavior: !movimento.matches ? "auto" : "smooth" });
  });

  const rodapeEl = $("#rodape");
  const assinaturaBox = $("#rodape-assinatura");
  const assinaturaJanela = assinaturaBox && $(".rodape-assinatura-janela", assinaturaBox);
  const assinaturaTrilho = assinaturaJanela && $(".rodape-assinatura-trilho", assinaturaJanela);
  const assinaturaGrupo = assinaturaTrilho && $(".rodape-assinatura-grupo", assinaturaTrilho);
  const assinaturaPausaBtn = assinaturaBox && $(".rodape-assinatura-pausa", assinaturaBox);

  if (rodapeEl && assinaturaBox && assinaturaJanela && assinaturaTrilho && assinaturaGrupo && !reduzido && typeof assinaturaTrilho.animate === "function") {
    const VELOCIDADE_ASS_PX_S = 42; // 35-50 px/s (lento, contemplativo e constante)
    let animAss = null;
    let visivelRodape = false;
    let pausadoAssManual = false;
    let hoverAss = false;
    let rateAtual = 1;
    let rateAlvo = 1;
    let rateRaf = 0;
    let rateUltimo = 0;
    let assRect = null;

    const atualizarBotaoPausaAss = () => {
      if (!assinaturaPausaBtn) return;
      assinaturaPausaBtn.hidden = !movimento.matches;
      assinaturaPausaBtn.setAttribute("aria-pressed", String(pausadoAssManual));
      assinaturaPausaBtn.title = pausadoAssManual ? "Retomar assinatura animada" : "Pausar assinatura animada";
      assinaturaPausaBtn.setAttribute("aria-label", assinaturaPausaBtn.title);
    };

    const criarOuAtualizarAnimAss = () => {
      const larguraGrupo = assinaturaGrupo.getBoundingClientRect().width;
      if (!larguraGrupo) return;
      const duracaoMs = Math.max(12000, Math.round((larguraGrupo / VELOCIDADE_ASS_PX_S) * 1000));
      let fracao = 0;
      if (animAss) {
        const timing = animAss.effect?.getComputedTiming?.();
        fracao = Number.isFinite(timing?.progress) ? timing.progress : 0;
        animAss.cancel();
      }
      animAss = assinaturaTrilho.animate(
        [{ transform: "translate3d(0, 0, 0)" }, { transform: "translate3d(-50%, 0, 0)" }],
        { duration: duracaoMs, iterations: Infinity, easing: "linear" }
      );
      animAss.currentTime = fracao * duracaoMs;
      animAss.playbackRate = Math.max(0.02, rateAtual);
      if (!visivelRodape || document.hidden || !movimento.matches || pausadoAssManual || rateAtual === 0) {
        animAss.pause();
      }
    };

    const passoRate = (agora) => {
      rateRaf = 0;
      if (!animAss) return;
      const dt = Math.min(48, Math.max(1, agora - rateUltimo));
      rateUltimo = agora;
      const dur = rateAlvo === 0 ? 320 : 360;
      const delta = dt / dur;
      if (rateAlvo < rateAtual) rateAtual = Math.max(rateAlvo, rateAtual - delta);
      else rateAtual = Math.min(rateAlvo, rateAtual + delta);

      if (rateAtual <= 0.004 && rateAlvo === 0) {
        rateAtual = 0;
        animAss.pause();
        return;
      }
      animAss.playbackRate = Math.max(0.02, rateAtual);
      if (animAss.playState === "paused" && visivelRodape && !document.hidden && movimento.matches && !pausadoAssManual) {
        animAss.play();
      }
      if (Math.abs(rateAtual - rateAlvo) > 0.004) {
        rateRaf = requestAnimationFrame(passoRate);
      } else {
        rateAtual = rateAlvo;
        animAss.playbackRate = Math.max(0.02, rateAtual);
      }
    };

    const ajustarVelocidadeAss = () => {
      const podeAnimar = visivelRodape && !document.hidden && movimento.matches;
      const deveRodar = podeAnimar && !pausadoAssManual && !hoverAss;
      rateAlvo = deveRodar ? 1 : 0;
      if (!animAss) return;
      if (!podeAnimar) {
        if (rateRaf) { cancelAnimationFrame(rateRaf); rateRaf = 0; }
        rateAtual = (!pausadoAssManual && !hoverAss) ? 1 : 0;
        animAss.pause();
        return;
      }
      if (!rateRaf && Math.abs(rateAtual - rateAlvo) > 0.004) {
        rateUltimo = performance.now();
        rateRaf = requestAnimationFrame(passoRate);
      } else if (deveRodar && animAss.playState === "paused") {
        rateAtual = 1;
        animAss.playbackRate = 1;
        animAss.play();
      } else if (!deveRodar && rateAtual === 0 && animAss.playState !== "paused") {
        animAss.pause();
      }
    };

    assinaturaPausaBtn?.addEventListener("click", () => {
      pausadoAssManual = !pausadoAssManual;
      atualizarBotaoPausaAss();
      ajustarVelocidadeAss();
    });

    sincronizarPausaRodape = (pausado) => {
      pausadoAssManual = Boolean(pausado);
      atualizarBotaoPausaAss();
      ajustarVelocidadeAss();
    };

    assinaturaJanela.addEventListener("pointerenter", (e) => {
      if (!podeApontar(e) || !movimento.matches) return;
      hoverAss = true;
      assRect = assinaturaBox.getBoundingClientRect();
      assinaturaBox.classList.add("em-hover");
      assinaturaBox.style.setProperty("--ass-hover", "1");
      const px = limitar(((e.clientX - assRect.left) / (assRect.width || 1)) * 100, 0, 100);
      assinaturaBox.style.setProperty("--ass-x", px.toFixed(1) + "%");
      ajustarVelocidadeAss();
    });
    assinaturaJanela.addEventListener("pointermove", (e) => {
      if (!hoverAss || !assRect || !podeApontar(e)) return;
      const px = limitar(((e.clientX - assRect.left) / (assRect.width || 1)) * 100, 0, 100);
      assinaturaBox.style.setProperty("--ass-x", px.toFixed(1) + "%");
    }, { passive: true });
    assinaturaJanela.addEventListener("pointerleave", (e) => {
      if (e.pointerType !== "mouse") return;
      hoverAss = false;
      assRect = null;
      assinaturaBox.classList.remove("em-hover");
      assinaturaBox.style.setProperty("--ass-hover", "0");
      ajustarVelocidadeAss();
    });

    if ("IntersectionObserver" in window) {
      new IntersectionObserver((entradas) => {
        visivelRodape = entradas.some((e) => e.isIntersecting);
        if (visivelRodape && !animAss) criarOuAtualizarAnimAss();
        ajustarVelocidadeAss();
      }, { threshold: 0.02 }).observe(rodapeEl);
    } else {
      visivelRodape = true;
    }

    atualizarBotaoPausaAss();
    criarOuAtualizarAnimAss();
    if (document.fonts?.ready) document.fonts.ready.then(criarOuAtualizarAnimAss);
    addEventListener("resize", criarOuAtualizarAnimAss);
    document.addEventListener("visibilitychange", ajustarVelocidadeAss);
    movimento.addEventListener("change", () => {
      atualizarBotaoPausaAss();
      ajustarVelocidadeAss();
    });
  }

  /* ---------- 10B. etapa 4: menu mobile, cópia de link público, galeria interativa e visualizador ---------- */
  const URL_PUBLICA_SITE = "https://otimizador.vencerdigital.com.br/";
  let fecharMenuMobile = () => {};
  let fecharLightbox = () => {};

  const elementosFundoModal = () => [$("nav.menu"), $("main"), $("footer")].filter(Boolean);
  let travasScroll = 0;
  let scrollTravadoY = 0;
  const travarScrollFundo = () => {
    if (travasScroll === 0) {
      scrollTravadoY = scrollY;
      document.body.classList.add("modal-aberto");
      elementosFundoModal().forEach((el) => { el.inert = true; });
    }
    travasScroll++;
  };
  const liberarScrollFundo = ({ restaurarPosicao = true } = {}) => {
    if (travasScroll <= 0) return;
    travasScroll--;
    if (travasScroll === 0) {
      elementosFundoModal().forEach((el) => { el.inert = false; });
      document.body.classList.remove("modal-aberto");
      if (restaurarPosicao && Math.abs(scrollY - scrollTravadoY) > 2) {
        window.scrollTo({ top: scrollTravadoY, behavior: "instant" });
      }
    }
  };

  const obterFocaveis = (container) =>
    $$('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])', container)
      .filter((el) => !el.hidden && el.offsetParent !== null);

  const manterFocoNoContainer = (e, container) => {
    if (e.key !== "Tab") return;
    const focaveis = obterFocaveis(container);
    if (!focaveis.length) return;
    const primeiro = focaveis[0];
    const ultimo = focaveis[focaveis.length - 1];
    if (e.shiftKey && (document.activeElement === primeiro || !container.contains(document.activeElement))) {
      e.preventDefault();
      ultimo.focus();
    } else if (!e.shiftKey && (document.activeElement === ultimo || !container.contains(document.activeElement))) {
      e.preventDefault();
      primeiro.focus();
    }
  };

  // --- Cópia de texto utilitária (URL pública e SHA-256) ---
  const copiarTexto = async (valor, msgSucesso, msgFallback) => {
    let copiado = false;
    if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
      try {
        await navigator.clipboard.writeText(valor);
        copiado = true;
      } catch {}
    }
    if (!copiado) {
      try {
        const ta = document.createElement("textarea");
        ta.value = valor;
        ta.setAttribute("readonly", "");
        ta.style.cssText = "position:fixed;left:-9999px;top:0;opacity:0;";
        document.body.append(ta);
        ta.focus();
        ta.select();
        copiado = document.execCommand("copy");
        ta.remove();
      } catch {}
    }
    if (copiado) avisar(msgSucesso);
    else avisar(msgFallback);
    return copiado;
  };

  // --- Cópia e visualização integral do SHA-256 da versão atual ---
  const btnCopiarSha = $("#copiar-sha");
  const btnVerSha = $("#ver-sha");
  const shaBox = $("#sha-completo-box");
  btnCopiarSha?.addEventListener("click", () => {
    const hash = versaoAtual?.sha256 || $("[data-sha-completo]")?.textContent?.trim() || "";
    if (!hash) return;
    copiarTexto(hash, "SHA-256 copiado!", "Copie o SHA-256: " + hash);
  });
  btnVerSha?.addEventListener("click", () => {
    if (!shaBox) return;
    const expandir = shaBox.hidden;
    shaBox.hidden = !expandir;
    btnVerSha.setAttribute("aria-expanded", String(expandir));
    btnVerSha.textContent = expandir ? "Ocultar completo" : "Ver completo";
  });

  // --- Cópia e compartilhamento da URL pública para PC Windows ---
  const copiarUrlPublica = () => copiarTexto(URL_PUBLICA_SITE, "Link copiado!", "Copie o endereço: " + URL_PUBLICA_SITE);

  $$("[data-copiar-site]").forEach((btn) => {
    btn.addEventListener("click", () => { copiarUrlPublica(); });
  });

  if (typeof navigator.share === "function") {
    $$("[data-compartilhar-site]").forEach((btn) => {
      btn.hidden = false;
      btn.addEventListener("click", async () => {
        try {
          await navigator.share({
            title: "Otimizador VencerDigital para Windows",
            text: "Otimizador gratuito para Windows 10 e 11 — acompanhe o desempenho do PC ou notebook, FPS e conexão.",
            url: URL_PUBLICA_SITE,
          });
        } catch (err) {
          if (err?.name !== "AbortError") copiarUrlPublica();
        }
      });
    });
  }

  // --- Painel lateral do menu mobile ---
  const menuToggle = $("#menu-toggle");
  const menuMobile = $("#menu-mobile");
  const menuMobileFechar = $("#menu-mobile-fechar");
  if (menuToggle && menuMobile) {
    let menuAberto = false;
    let menuFecharTimer = null;
    let menuTravaAtiva = false;
    const mqDesktopMenu = matchMedia("(min-width: 1120px)");

    const aoTeclaMenu = (e) => {
      if (!menuAberto) return;
      if (e.key === "Escape") {
        e.preventDefault();
        fecharMenuMobile({ restaurarFoco: true });
        return;
      }
      manterFocoNoContainer(e, menuMobile);
    };

    const abrirMenuMobile = () => {
      if (menuAberto) return;
      fecharLightbox({ restaurarFoco: false });
      clearTimeout(menuFecharTimer);
      menuAberto = true;
      menuMobile.hidden = false;
      menuToggle.setAttribute("aria-expanded", "true");
      menuToggle.setAttribute("aria-label", "Fechar menu de navegação");
      pausarArea("menu");
      if (!menuTravaAtiva) {
        travarScrollFundo();
        menuTravaAtiva = true;
      }
      document.addEventListener("keydown", aoTeclaMenu);
      requestAnimationFrame(() => {
        if (!menuAberto) return;
        menuMobile.classList.add("aberto");
        (menuMobileFechar || obterFocaveis(menuMobile)[0])?.focus();
      });
    };

    fecharMenuMobile = ({ restaurarFoco = true, restaurarScroll = true } = {}) => {
      if (!menuAberto) return;
      menuAberto = false;
      menuMobile.classList.remove("aberto");
      menuToggle.setAttribute("aria-expanded", "false");
      menuToggle.setAttribute("aria-label", "Abrir menu de navegação");
      document.removeEventListener("keydown", aoTeclaMenu);
      if (menuTravaAtiva) {
        liberarScrollFundo({ restaurarPosicao: restaurarScroll });
        menuTravaAtiva = false;
      }
      retomarArea("menu");
      const concluir = () => {
        if (!menuAberto) menuMobile.hidden = true;
        if (restaurarFoco) menuToggle.focus();
      };
      if (!movimento.matches) concluir();
      else {
        clearTimeout(menuFecharTimer);
        menuFecharTimer = setTimeout(concluir, 260);
      }
    };

    menuToggle.addEventListener("click", () => {
      if (menuAberto) fecharMenuMobile({ restaurarFoco: true });
      else abrirMenuMobile();
    });
    menuMobileFechar?.addEventListener("click", () => fecharMenuMobile({ restaurarFoco: true }));
    $$("[data-menu-fechar]", menuMobile).forEach((el) => {
      el.addEventListener("click", () => fecharMenuMobile({ restaurarFoco: true }));
    });
    $$("a[href]", menuMobile).forEach((link) => {
      link.addEventListener("click", (e) => {
        const href = link.getAttribute("href") || "";
        if (href.startsWith("#")) {
          e.preventDefault();
          const destino = $(href);
          fecharMenuMobile({ restaurarFoco: false, restaurarScroll: false });
          if (destino) {
            requestAnimationFrame(() => {
              destino.scrollIntoView({ behavior: movimento.matches ? "smooth" : "auto", block: "start" });
            });
          }
        } else {
          fecharMenuMobile({ restaurarFoco: false, restaurarScroll: false });
        }
      });
    });
    mqDesktopMenu.addEventListener("change", () => {
      if (mqDesktopMenu.matches && menuAberto) fecharMenuMobile({ restaurarFoco: false });
    });
    addEventListener("orientationchange", () => {
      if (mqDesktopMenu.matches && menuAberto) fecharMenuMobile({ restaurarFoco: false });
    });
  }

  // --- Galeria interativa (fonte única lida do HTML semântico) + Visualizador ampliado (Lightbox) ---
  const galeriaSec = $("#galeria");
  const vitrineEl = $("#galeria-vitrine");
  const filtrosEl = $("#galeria-filtros");
  const gradeCompletaEl = $("#galeria-grade-completa");
  const expandirBtn = $("#galeria-expandir");
  const vitrinePalcoBtn = $("#vitrine-palco-btn");
  const vitrineImg = $("#vitrine-img");
  const vitrineErro = $("#vitrine-erro");
  const vitrineCat = $("#vitrine-cat");
  const vitrineCont = $("#vitrine-cont");
  const vitrineTitulo = $("#vitrine-titulo");
  const vitrineDesc = $("#vitrine-desc");
  const vitrineGrupoSub = $("#vitrine-grupo-sub");
  const vitrineAnt = $("#vitrine-ant");
  const vitrineProx = $("#vitrine-prox");
  const vitrineAmpliar = $("#vitrine-ampliar");
  const vitrineThumbs = $("#vitrine-thumbs");

  const lbDialog = $("#lightbox");
  const lbCat = $("#lb-cat");
  const lbCont = $("#lb-cont");
  const lbZoomOut = $("#lb-zoom-out");
  const lbZoomIn = $("#lb-zoom-in");
  const lbZoomReset = $("#lb-zoom-reset");
  const lbZoomVal = $("#lb-zoom-val");
  const lbFechar = $("#lb-fechar");
  const lbAnt = $("#lb-ant");
  const lbProx = $("#lb-prox");
  const lbVisor = $("#lb-visor");
  const lbImg = $("#lb-img");
  const lbTitulo = $("#lb-titulo");
  const lbDesc = $("#lb-desc");
  const lbAnuncio = $("#lb-anuncio");

  if (galeriaSec && vitrineEl && filtrosEl && gradeCompletaEl) {
    // 1. Extrai fonte única de dados dos 7 grupos e 22 capturas diretamente do HTML
    const gruposGaleria = [];
    const todasTelas = [];
    $$(".galeria-grupo", gradeCompletaEl).forEach((grupoEl, gIdx) => {
      const nomeBruto = grupoEl.querySelector("h3")?.textContent.replace(/\s+/g, " ").trim() || `Grupo ${gIdx + 1}`;
      const nomeGrupo = nomeBruto.replace(/\s*&\s*/g, " e ");
      const subGrupo = grupoEl.querySelector(".sub")?.textContent.replace(/\s+/g, " ").trim() || "";
      const idGrupo = `grupo-${gIdx + 1}`;
      const itensGrupo = [];
      $$(".tela-card", grupoEl).forEach((cardEl) => {
        const img = cardEl.querySelector("img");
        const src = img?.getAttribute("src") || "";
        const alt = img?.getAttribute("alt") || "";
        const titulo = cardEl.querySelector("figcaption b")?.textContent.trim() || alt;
        const desc = cardEl.querySelector("figcaption span")?.textContent.trim() || "";
        const item = {
          indiceGlobal: todasTelas.length,
          grupoId: idGrupo,
          grupoNome: nomeGrupo,
          grupoSub: subGrupo,
          src,
          thumbSrc: src.replace("img/telas/", "img/telas/mini/"),
          alt,
          titulo,
          desc,
        };
        todasTelas.push(item);
        itensGrupo.push(item);

        // Torna cada figura da grade expandida clicável/teclável para abrir o visualizador ampliado
        if (img && !cardEl.dataset.interativo) {
          cardEl.dataset.interativo = "1";
          const gatilho = document.createElement("button");
          gatilho.type = "button";
          gatilho.className = "tela-card-gatilho";
          gatilho.setAttribute("aria-label", `Ampliar captura ${titulo} (${nomeGrupo})`);
          img.replaceWith(gatilho);
          gatilho.append(img);
          gatilho.addEventListener("click", () => {
            categoriaAtiva = "todas";
            indiceNaLista = item.indiceGlobal;
            atualizarFiltrosUI();
            renderizarThumbs();
            exibirCapturaAtual({ animar: false, rolarThumb: false });
            abrirLightbox(item.indiceGlobal, gatilho);
          });
        }
      });
      gruposGaleria.push({ id: idGrupo, nome: nomeGrupo, sub: subGrupo, itens: itensGrupo });
    });

    const categorias = [
      { id: "todas", nome: "Todas", itens: todasTelas },
      ...gruposGaleria,
    ];
    let categoriaAtiva = "todas";
    let indiceNaLista = 0;
    let galeriaExpandida = false;
    let trocaSeq = 0;
    let galeriaAtivada = false;
    const precarregadas = new Set();

    const listaAtual = () => categorias.find((c) => c.id === categoriaAtiva)?.itens || todasTelas;
    const formatarPar = (i, total) => `${String(i + 1).padStart(2, "0")} / ${String(total).padStart(2, "0")}`;

    const precarregarUrl = (url) => {
      if (!url || precarregadas.has(url)) return;
      precarregadas.add(url);
      const im = new Image();
      im.decoding = "async";
      im.src = url;
    };

    const precarregarVizinhas = (lista, idx) => {
      if (!galeriaAtivada || lista.length < 2) return;
      precarregarUrl(lista[(idx + 1) % lista.length]?.src);
      precarregarUrl(lista[(idx - 1 + lista.length) % lista.length]?.src);
    };

    // 2. Renderiza filtros acessíveis
    const botoesFiltro = new Map();
    categorias.forEach((cat) => {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "galeria-filtro";
      btn.dataset.cat = cat.id;
      btn.setAttribute("aria-pressed", String(cat.id === categoriaAtiva));
      btn.innerHTML = `<span>${cat.nome}</span><span class="filtro-qtd">${cat.itens.length}</span>`;
      btn.addEventListener("click", () => {
        galeriaAtivada = true;
        if (categoriaAtiva === cat.id) return;
        categoriaAtiva = cat.id;
        indiceNaLista = 0;
        atualizarFiltrosUI(true);
        renderizarThumbs();
        exibirCapturaAtual({ animar: true, rolarThumb: true });
      });
      filtrosEl.append(btn);
      botoesFiltro.set(cat.id, btn);
    });

    const centralizarNoTrilho = (trilho, item) => {
      if (!trilho || !item || trilho.scrollWidth <= trilho.clientWidth + 2) return;
      const tr = trilho.getBoundingClientRect();
      const ir = item.getBoundingClientRect();
      const alvo = trilho.scrollLeft + (ir.left - tr.left) - (tr.width - ir.width) / 2;
      trilho.scrollTo({ left: Math.max(0, alvo), behavior: movimento.matches ? "smooth" : "auto" });
    };

    const atualizarFiltrosUI = (rolarAtivo = false) => {
      botoesFiltro.forEach((btn, id) => {
        const ativo = id === categoriaAtiva;
        btn.setAttribute("aria-pressed", String(ativo));
        if (ativo && rolarAtivo) centralizarNoTrilho(filtrosEl, btn);
      });
    };

    let botoesThumb = [];
    const ativarMidiaThumbs = () => {
      if (!vitrineThumbs) return;
      $$("img[data-src]", vitrineThumbs).forEach((img) => {
        const url = img.dataset.src;
        if (!url) return;
        img.loading = "lazy";
        img.decoding = "async";
        img.src = url;
        img.removeAttribute("data-src");
      });
    };

    const renderizarThumbs = () => {
      if (!vitrineThumbs) return;
      const lista = listaAtual();
      vitrineThumbs.textContent = "";
      botoesThumb = [];
      const frag = document.createDocumentFragment();
      lista.forEach((item, idx) => {
        const wrap = document.createElement("div");
        wrap.setAttribute("role", "listitem");
        const btn = document.createElement("button");
        btn.type = "button";
        btn.className = "vitrine-thumb";
        btn.dataset.idx = String(idx);
        btn.setAttribute("aria-label", `${item.titulo} — ${item.grupoNome}`);
        btn.setAttribute("aria-current", idx === indiceNaLista ? "true" : "false");
        const img = document.createElement("img");
        img.alt = "";
        img.width = 360;
        img.height = 225;
        img.loading = "lazy";
        img.decoding = "async";
        img.onerror = () => {
          if (img.dataset.fallbackDone) return;
          img.dataset.fallbackDone = "1";
          img.src = item.src;
        };
        // Miniaturas locais 360x225 (~9 KB) sob demanda; palco e lightbox preservam as originais 1600x1000.
        const urlMini = item.thumbSrc || item.src;
        if (galeriaAtivada || item.src.includes("inicio.webp")) img.src = urlMini;
        else img.dataset.src = urlMini;
        const nome = document.createElement("span");
        nome.textContent = item.titulo;
        btn.append(img, nome);
        btn.addEventListener("click", () => {
          galeriaAtivada = true;
          ativarMidiaThumbs();
          indiceNaLista = idx;
          exibirCapturaAtual({ animar: true, rolarThumb: true });
        });
        wrap.append(btn);
        frag.append(wrap);
        botoesThumb.push(btn);
      });
      vitrineThumbs.append(frag);
    };

    const exibirCapturaAtual = ({ animar = true, rolarThumb = false } = {}) => {
      const lista = listaAtual();
      if (!lista.length) return;
      indiceNaLista = ((indiceNaLista % lista.length) + lista.length) % lista.length;
      const item = lista[indiceNaLista];
      const seq = ++trocaSeq;

      if (vitrineCat) vitrineCat.textContent = item.grupoNome;
      if (vitrineCont) vitrineCont.textContent = formatarPar(indiceNaLista, lista.length);
      if (vitrineTitulo) vitrineTitulo.textContent = item.titulo;
      if (vitrineDesc) vitrineDesc.textContent = item.desc;
      if (vitrineGrupoSub) vitrineGrupoSub.textContent = item.grupoSub;
      if (vitrinePalcoBtn) vitrinePalcoBtn.setAttribute("aria-label", `Ampliar captura ${item.titulo} (${item.grupoNome})`);

      botoesThumb.forEach((btn, idx) => {
        const ativo = idx === indiceNaLista;
        btn.setAttribute("aria-current", ativo ? "true" : "false");
        if (ativo && rolarThumb) centralizarNoTrilho(vitrineThumbs, btn);
      });

      if (vitrineErro) vitrineErro.hidden = true;
      if (vitrineImg) {
        if (vitrineImg.getAttribute("src") !== item.src) {
          if (animar && movimento.matches) vitrinePalcoBtn?.classList.add("trocando");
          const loader = new Image();
          loader.decoding = "async";
          loader.onload = () => {
            if (seq !== trocaSeq) return;
            vitrineImg.src = item.src;
            vitrineImg.alt = item.alt;
            vitrinePalcoBtn?.classList.remove("trocando");
            if (vitrineErro) vitrineErro.hidden = true;
          };
          loader.onerror = () => {
            if (seq !== trocaSeq) return;
            vitrinePalcoBtn?.classList.remove("trocando");
            if (vitrineErro) vitrineErro.hidden = false;
          };
          loader.src = item.src;
        } else {
          vitrineImg.alt = item.alt;
          vitrinePalcoBtn?.classList.remove("trocando");
        }
      }
      precarregarVizinhas(lista, indiceNaLista);
    };

    const navegarVitrine = (delta) => {
      galeriaAtivada = true;
      ativarMidiaThumbs();
      const lista = listaAtual();
      if (!lista.length) return;
      indiceNaLista = (indiceNaLista + delta + lista.length) % lista.length;
      exibirCapturaAtual({ animar: true, rolarThumb: true });
    };

    vitrineAnt?.addEventListener("click", () => navegarVitrine(-1));
    vitrineProx?.addEventListener("click", () => navegarVitrine(1));

    // Gestos horizontais (swipe) no palco sem bloquear rolagem vertical natural
    if (vitrinePalcoBtn) {
      let swipeX = 0, swipeY = 0, swipeAtivo = false, swipeMoveu = false;
      vitrinePalcoBtn.addEventListener("touchstart", (e) => {
        if (e.touches.length !== 1) return;
        swipeX = e.touches[0].clientX;
        swipeY = e.touches[0].clientY;
        swipeAtivo = true;
        swipeMoveu = false;
      }, { passive: true });
      vitrinePalcoBtn.addEventListener("touchend", (e) => {
        if (!swipeAtivo || !e.changedTouches.length) return;
        swipeAtivo = false;
        const dx = e.changedTouches[0].clientX - swipeX;
        const dy = e.changedTouches[0].clientY - swipeY;
        if (Math.abs(dx) > 42 && Math.abs(dx) > Math.abs(dy) * 1.4) {
          swipeMoveu = true;
          navegarVitrine(dx < 0 ? 1 : -1);
          setTimeout(() => { swipeMoveu = false; }, 220);
        }
      }, { passive: true });
      vitrinePalcoBtn.addEventListener("click", () => {
        if (swipeMoveu) return;
        abrirLightbox(indiceNaLista, vitrinePalcoBtn);
      });
    }

    vitrineAmpliar?.addEventListener("click", () => {
      abrirLightbox(indiceNaLista, vitrineAmpliar);
    });

    vitrineEl.addEventListener("keydown", (e) => {
      if (e.key === "ArrowRight") { e.preventDefault(); navegarVitrine(1); }
      else if (e.key === "ArrowLeft") { e.preventDefault(); navegarVitrine(-1); }
    });

    // Expandir / recolher todas as 22 capturas preservando categoria e seleção
    if (expandirBtn) {
      const rotuloExp = $("[data-expandir-rotulo]", expandirBtn);
      const atualizarExpandir = () => {
        galeriaSec.classList.toggle("expandida", galeriaExpandida);
        expandirBtn.setAttribute("aria-expanded", String(galeriaExpandida));
        if (rotuloExp) {
          rotuloExp.textContent = galeriaExpandida
            ? "Recolher grade completa"
            : `Ver todas as ${todasTelas.length} telas`;
        }
        if (galeriaExpandida) {
          // Garante visibilidade imediata dos cards expandidos (sem depender de revelação antiga)
          $$(".tela-card", gradeCompletaEl).forEach((el) => el.classList.add("visto"));
        }
      };
      expandirBtn.hidden = false;
      atualizarExpandir();
      expandirBtn.addEventListener("click", () => {
        galeriaAtivada = true;
        galeriaExpandida = !galeriaExpandida;
        atualizarExpandir();
      });
    }

    // Ativa hidratação das miniaturas e pré-carregamento seletivo somente quando #galeria se aproxima da viewport
    if ("IntersectionObserver" in window) {
      const obsGal = new IntersectionObserver((entradas) => {
        if (entradas.some((e) => e.isIntersecting)) {
          galeriaAtivada = true;
          ativarMidiaThumbs();
          precarregarVizinhas(listaAtual(), indiceNaLista);
          obsGal.disconnect();
        }
      }, { rootMargin: "320px 0px" });
      obsGal.observe(galeriaSec);
    } else {
      galeriaAtivada = true;
    }

    // Inicializa vitrine compacta
    vitrineEl.hidden = false;
    renderizarThumbs();
    exibirCapturaAtual({ animar: false, rolarThumb: false });

    // --- Visualizador ampliado profissional (Lightbox com zoom, pan e acessibilidade) ---
    let lbAberto = false;
    let lbTravaAtiva = false;
    let lbOrigemFoco = null;
    let lbIndice = 0;
    let lbZoom = 1;
    let lbPanX = 0;
    let lbPanY = 0;
    const LB_ZOOM_MIN = 1;
    const LB_ZOOM_MAX = 3.5;
    const LB_ZOOM_PASSO = 0.5;
    const ponteirosLb = new Map();
    let arrastoLb = null;
    let pinçaLb = null;
    let swipeLb = null;

    const limitarPan = () => {
      if (!lbVisor || !lbImg || lbZoom <= 1) {
        lbPanX = 0;
        lbPanY = 0;
        return;
      }
      const vr = lbVisor.getBoundingClientRect();
      const baseW = lbImg.offsetWidth || vr.width;
      const baseH = lbImg.offsetHeight || vr.height;
      const maxX = Math.max(0, (baseW * lbZoom - vr.width) / 2);
      const maxY = Math.max(0, (baseH * lbZoom - vr.height) / 2);
      lbPanX = limitar(lbPanX, -maxX, maxX);
      lbPanY = limitar(lbPanY, -maxY, maxY);
    };

    const aplicarTransformLb = () => {
      limitarPan();
      if (lbImg) {
        lbImg.style.transform = lbZoom <= 1
          ? "translate3d(0, 0, 0) scale(1)"
          : `translate3d(${lbPanX.toFixed(1)}px, ${lbPanY.toFixed(1)}px, 0) scale(${lbZoom.toFixed(3)})`;
      }
      lbVisor?.classList.toggle("ampliado", lbZoom > 1);
      if (lbZoomVal) lbZoomVal.textContent = Math.round(lbZoom * 100) + "%";
      if (lbZoomOut) lbZoomOut.disabled = lbZoom <= LB_ZOOM_MIN + 0.01;
      if (lbZoomIn) lbZoomIn.disabled = lbZoom >= LB_ZOOM_MAX - 0.01;
      if (lbZoomReset) lbZoomReset.disabled = lbZoom <= LB_ZOOM_MIN + 0.01 && Math.abs(lbPanX) < 1 && Math.abs(lbPanY) < 1;
    };

    const definirZoomLb = (novoZoom) => {
      lbZoom = limitar(Math.round(novoZoom * 100) / 100, LB_ZOOM_MIN, LB_ZOOM_MAX);
      if (lbZoom <= 1) { lbPanX = 0; lbPanY = 0; }
      aplicarTransformLb();
    };

    const restaurarZoomLb = () => {
      lbZoom = 1;
      lbPanX = 0;
      lbPanY = 0;
      aplicarTransformLb();
    };

    const renderizarLightbox = () => {
      const lista = listaAtual();
      if (!lista.length) return;
      lbIndice = ((lbIndice % lista.length) + lista.length) % lista.length;
      const item = lista[lbIndice];
      restaurarZoomLb();
      if (lbImg) {
        lbImg.src = item.src;
        lbImg.alt = item.alt;
      }
      if (lbCat) lbCat.textContent = item.grupoNome;
      if (lbCont) lbCont.textContent = formatarPar(lbIndice, lista.length);
      if (lbTitulo) lbTitulo.textContent = item.titulo;
      if (lbDesc) lbDesc.textContent = item.desc;
      if (lbAnuncio) lbAnuncio.textContent = `${item.titulo}, ${item.grupoNome}, imagem ${lbIndice + 1} de ${lista.length}.`;

      // Mantém a vitrine sincronizada com a captura visualizada no lightbox
      indiceNaLista = lbIndice;
      exibirCapturaAtual({ animar: false, rolarThumb: true });
      precarregarVizinhas(lista, lbIndice);
    };

    const aoTeclaLightbox = (e) => {
      if (!lbAberto) return;
      const temMod = e.ctrlKey || e.metaKey || e.altKey;
      if (e.key === "Escape") {
        e.preventDefault();
        fecharLightbox({ restaurarFoco: true });
      } else if (!temMod && e.key === "ArrowRight") {
        e.preventDefault();
        lbIndice++;
        renderizarLightbox();
      } else if (!temMod && e.key === "ArrowLeft") {
        e.preventDefault();
        lbIndice--;
        renderizarLightbox();
      } else if (!temMod && (e.key === "+" || e.key === "=")) {
        e.preventDefault();
        definirZoomLb(lbZoom + LB_ZOOM_PASSO);
      } else if (!temMod && e.key === "-") {
        e.preventDefault();
        definirZoomLb(lbZoom - LB_ZOOM_PASSO);
      } else if (!temMod && e.key === "0") {
        e.preventDefault();
        restaurarZoomLb();
      } else if (e.key === "Tab" && lbDialog) {
        manterFocoNoContainer(e, lbDialog);
      }
    };

    function abrirLightbox(idx, origemEl = null) {
      if (!lbDialog) return;
      fecharMenuMobile({ restaurarFoco: false, restaurarScroll: false });
      lbOrigemFoco = origemEl || document.activeElement;
      lbIndice = idx;
      galeriaAtivada = true;
      if (!lbAberto) {
        lbAberto = true;
        pausarArea("visualizador");
        if (!lbTravaAtiva) {
          travarScrollFundo();
          lbTravaAtiva = true;
        }
        if (typeof lbDialog.showModal === "function") {
          if (!lbDialog.open) lbDialog.showModal();
        } else {
          lbDialog.setAttribute("open", "");
        }
        document.addEventListener("keydown", aoTeclaLightbox);
        requestAnimationFrame(() => {
          lbDialog.classList.add("aberto");
          lbFechar?.focus();
        });
      }
      renderizarLightbox();
    }

    fecharLightbox = ({ restaurarFoco = true } = {}) => {
      if (!lbDialog || !lbAberto) return;
      lbAberto = false;
      lbDialog.classList.remove("aberto");
      document.removeEventListener("keydown", aoTeclaLightbox);
      ponteirosLb.clear();
      arrastoLb = null;
      pinçaLb = null;
      swipeLb = null;
      lbVisor?.classList.remove("arrastando");
      restaurarZoomLb();
      if (typeof lbDialog.close === "function" && lbDialog.open) lbDialog.close();
      else lbDialog.removeAttribute("open");
      if (lbTravaAtiva) {
        liberarScrollFundo({ restaurarPosicao: true });
        lbTravaAtiva = false;
      }
      retomarArea("visualizador");
      if (restaurarFoco && lbOrigemFoco && typeof lbOrigemFoco.focus === "function" && document.contains(lbOrigemFoco)) {
        lbOrigemFoco.focus();
      }
      lbOrigemFoco = null;
    };

    lbDialog?.addEventListener("cancel", (e) => {
      e.preventDefault();
      fecharLightbox({ restaurarFoco: true });
    });
    lbDialog?.addEventListener("click", (e) => {
      if (e.target === lbDialog) fecharLightbox({ restaurarFoco: true });
    });
    lbFechar?.addEventListener("click", () => fecharLightbox({ restaurarFoco: true }));
    lbAnt?.addEventListener("click", () => { lbIndice--; renderizarLightbox(); });
    lbProx?.addEventListener("click", () => { lbIndice++; renderizarLightbox(); });
    lbZoomIn?.addEventListener("click", () => definirZoomLb(lbZoom + LB_ZOOM_PASSO));
    lbZoomOut?.addEventListener("click", () => definirZoomLb(lbZoom - LB_ZOOM_PASSO));
    lbZoomReset?.addEventListener("click", restaurarZoomLb);

    if (lbVisor) {
      lbVisor.addEventListener("dblclick", () => {
        if (lbZoom > 1.05) restaurarZoomLb();
        else definirZoomLb(2);
      });
      lbVisor.addEventListener("wheel", (e) => {
        if (!lbAberto || e.ctrlKey || e.metaKey) return;
        e.preventDefault();
        definirZoomLb(lbZoom + (e.deltaY < 0 ? 0.25 : -0.25));
      }, { passive: false });

      lbVisor.addEventListener("pointerdown", (e) => {
        if (!lbAberto || e.button > 0) return;
        lbVisor.setPointerCapture?.(e.pointerId);
        ponteirosLb.set(e.pointerId, { x: e.clientX, y: e.clientY });

        if (ponteirosLb.size === 2) {
          const pts = [...ponteirosLb.values()];
          const dist = Math.hypot(pts[1].x - pts[0].x, pts[1].y - pts[0].y) || 1;
          pinçaLb = { distInicial: dist, zoomInicial: lbZoom };
          arrastoLb = null;
          swipeLb = null;
        } else if (ponteirosLb.size === 1) {
          if (lbZoom > 1) {
            arrastoLb = { id: e.pointerId, x0: e.clientX, y0: e.clientY, px0: lbPanX, py0: lbPanY };
            lbVisor.classList.add("arrastando");
          } else {
            swipeLb = { id: e.pointerId, x0: e.clientX, y0: e.clientY };
          }
        }
      });

      lbVisor.addEventListener("pointermove", (e) => {
        if (!ponteirosLb.has(e.pointerId)) return;
        ponteirosLb.set(e.pointerId, { x: e.clientX, y: e.clientY });
        if (pinçaLb && ponteirosLb.size === 2) {
          const pts = [...ponteirosLb.values()];
          const dist = Math.hypot(pts[1].x - pts[0].x, pts[1].y - pts[0].y) || 1;
          definirZoomLb(pinçaLb.zoomInicial * (dist / pinçaLb.distInicial));
        } else if (arrastoLb && arrastoLb.id === e.pointerId && lbZoom > 1) {
          lbPanX = arrastoLb.px0 + (e.clientX - arrastoLb.x0);
          lbPanY = arrastoLb.py0 + (e.clientY - arrastoLb.y0);
          aplicarTransformLb();
        }
      });

      const soltarPonteiroLb = (e) => {
        if (swipeLb && swipeLb.id === e.pointerId && lbZoom <= 1 && !pinçaLb) {
          const dx = e.clientX - swipeLb.x0;
          const dy = e.clientY - swipeLb.y0;
          if (Math.abs(dx) > 48 && Math.abs(dx) > Math.abs(dy) * 1.4) {
            lbIndice += dx < 0 ? 1 : -1;
            renderizarLightbox();
          }
        }
        ponteirosLb.delete(e.pointerId);
        if (ponteirosLb.size < 2) pinçaLb = null;
        if (arrastoLb?.id === e.pointerId) {
          arrastoLb = null;
          lbVisor.classList.remove("arrastando");
        }
        if (swipeLb?.id === e.pointerId) swipeLb = null;
      };
      lbVisor.addEventListener("pointerup", soltarPonteiroLb);
      lbVisor.addEventListener("pointercancel", soltarPonteiroLb);
    }

    addEventListener("resize", () => {
      if (lbAberto && lbZoom > 1) aplicarTransformLb();
    });

    // Exposição somente-leitura para auditoria de testes da galeria e visualizador
    galeriaSec.__galeriaEstado = () => ({
      totalGrupos: gruposGaleria.length,
      totalTelas: todasTelas.length,
      categoriaAtiva,
      indiceNaLista,
      listaQtd: listaAtual().length,
      expandida: galeriaExpandida,
      lightboxAberto: lbAberto,
      lightboxZoom: lbZoom,
      lightboxPan: { x: Math.round(lbPanX), y: Math.round(lbPanY) },
    });
  }

  /* ---------- 8. rolagem dinâmica ---------- */
  if (reduzido) return;

  // posição na página sem contar transformações (evita que o efeito mude a própria medida)
  const topoNaPagina = (el) => { let y = 0, n = el; while (n) { y += n.offsetTop; n = n.offsetParent; } return y; };

  const alvosRola = $$("[data-rola]");
  const barra = $(".progresso i");
  let medidas = [];
  let alturaTopo = innerHeight;
  let alturaDoc = document.documentElement.scrollHeight;
  let vagaCaixa = null;

  const mqDesktopTopo = matchMedia("(min-width: 1120px)");
  const pular = $(".pular-demo");
  pular?.addEventListener("click", () => {
    // Preservar a âncora, o foco e o histórico nativos, sem percorrer as cenas.
    raiz.classList.add("salto-direto");
    requestAnimationFrame(() => raiz.classList.remove("salto-direto"));
  });

  // Por dentro fica em fluxo se a composição inteira não couber sob o menu.
  const destaque = $("#destaque");
  const miolo = $(".destaque-miolo");
  const argumentos = $$(".acende li");
  let presa = null;
  function medirDestaque() {
    if (!destaque || !miolo) return;
    const cabe = movimento.matches && mqDesktopTopo.matches && innerHeight >= 680 &&
      miolo.getBoundingClientRect().height <= innerHeight;
    destaque.classList.toggle("presa", cabe);
    if (!cabe) {
      presa = null;
      destaque.style.removeProperty("--progresso");
      argumentos.forEach(li => li.classList.remove("acesa"));
      return;
    }
    const r = destaque.getBoundingClientRect();
    presa = { topo: r.top + scrollY, curso: r.height - innerHeight, ultimo: -1 };
  }
  function atualizarDestaque(y) {
    if (!presa || presa.curso <= 0) return;
    const p = limitar((y - presa.topo) / presa.curso, 0, 1);
    if (p === presa.ultimo) return;
    presa.ultimo = p;
    destaque.style.setProperty("--progresso", p.toFixed(4));
    const etapa = Math.floor(p * argumentos.length);
    argumentos.forEach((li, i) => li.classList.toggle("acesa", i <= etapa));
  }
  const gruposLaterais = [topoTexto, topoLado].filter(Boolean);
  let lateraisInertes = false;
  const LIMITE_OCULTAR_LATERAL = 0.08;
  const LIMITE_MOSTRAR_LATERAL = 0.14;
  function definirLateraisInertes(inativo) {
    if (lateraisInertes === inativo) return;
    lateraisInertes = inativo;
    const focoAtual = document.activeElement;
    for (const el of gruposLaterais) {
      if (inativo && focoAtual && el.contains(focoAtual) && typeof focoAtual.blur === "function") {
        focoAtual.blur();
      }
      el.inert = inativo;
      el.classList.toggle("oculto-interacao", inativo);
    }
    if (inativo) {
      retomarArea("textos:focus");
      retomarArea("textos:hover");
      retomarArea("miniaturas:focus");
      retomarArea("miniaturas:hover");
    }
  }

  // O sticky mantém a origem durante o percurso. No fim, seu próprio
  // limite inferior solta a janela, já alinhada com a caixa da parada.
  const passagem = $(".passagem");
  const viajante = $("#viajante");
  const parada = $("#parada-1");
  const apresenta = $("#apresenta");
  const podeViajar = passagem && vaga && viajante && parada && apresenta &&
    $(".trilho-janela", vaga) && CSS.supports("position", "sticky");
  const suave = (t) => {
    const p = limitar(t, 0, 1);
    return p * p * (3 - 2 * p);
  };
  let viagem = null;

  // A cena é local. Nunca aciona o trocador de pilar nem o plano de otimização.
  // Transições entre telas são acionadas por limiares de progresso com histerese
  // e executadas com duração curta no mesmo loop de rAF, garantindo que nenhuma
  // captura permaneça misturada em repouso.
  const moldura = viajante && $(".moldura", viajante);
  const fundo = $(".fundo-cenas");
  const legenda = $(".legenda-cena");
  const narrativaEl = fundo && $(".narrativa-cena", fundo);
  const narrativaIdEl = narrativaEl && $(".narrativa-id", narrativaEl);
  const narrativaTitEl = narrativaEl && $(".narrativa-titulo", narrativaEl);
  const narrativaDescEl = narrativaEl && $(".narrativa-desc", narrativaEl);
  const azul = ["#123C8C", "#2E7BE0"];
  const profundo = ["#0C1E44", "#123C8C"];
  const roxo = ["#4C1D95", "#8A5CF6"];
  const rede = ["#0B5A6E", "#22D3EE"];
  const fim = ["#0C1E44", "#0C1E44"];
  const NARRATIVAS = [
    {
      lado: "esquerda",
      acento: "#22D3EE",
      id: "01 / DESEMPENHO",
      tituloAntes: "Visão clara ",
      tituloAcento: "do sistema.",
      desc: "Acompanhe a nota de saúde, o perfil ativo e o consumo de recursos no dia a dia.",
    },
    {
      lado: "direita",
      acento: "#22D3EE",
      id: "02 / DIAGNÓSTICO",
      tituloAntes: "Saiba o que ",
      tituloAcento: "pede atenção.",
      desc: "Veja os itens da nota, os componentes do PC e alertas de estabilidade do Windows.",
    },
    {
      lado: "esquerda",
      acento: "#C4B5FD",
      id: "03 / JOGOS",
      tituloAntes: "Controle ",
      tituloAcento: "em cada partida.",
      desc: "Ative o Modo Jogo para priorizar a execução e acompanhar FPS, CPU e placa de vídeo.",
    },
    {
      lado: "direita",
      acento: "#67E8F9",
      id: "04 / REDE",
      tituloAntes: "Estabilidade ",
      tituloAcento: "da conexão.",
      desc: "Meça o ping, identifique perdas de pacotes e avalie a rota até os servidores.",
    },
    {
      lado: "esquerda",
      acento: "#67E8F9",
      id: "05 / DNS",
      tituloAntes: "Compare ",
      tituloAcento: "provedores DNS.",
      desc: "Teste o tempo de resposta de seis servidores e reverta a troca quando quiser.",
    },
    {
      lado: "direita",
      acento: "#67E8F9",
      id: "06 / ARMAZENAMENTO",
      tituloAntes: "Limpeza ",
      tituloAcento: "transparente.",
      desc: "Confira arquivos temporários e o espaço que pode ser liberado antes de confirmar.",
    },
  ];
  const cenas = [
    { de: 0, narrativa: null },
    { de: 12, foto: "inicio", cores: azul, narrativa: 0, texto: "01 / DESEMPENHO — Visão clara do sistema." },
    { de: 20, foto: "inicio", cores: azul, narrativa: 0, texto: "01 / DESEMPENHO — Visão clara do sistema." },
    { de: 27, foto: "diagnostico-verificacoes", cores: profundo, narrativa: 1, texto: "02 / DIAGNÓSTICO — Saiba o que pede atenção." },
    { de: 41, foto: "jogos-modo-jogo", cores: roxo, narrativa: 2, texto: "03 / JOGOS — Controle em cada partida." },
    { de: 54, foto: "rede-conexao", cores: rede, narrativa: 3, texto: "04 / REDE — Estabilidade da conexão." },
    { de: 67, foto: "rede-dns", cores: rede, narrativa: 4, texto: "05 / DNS — Compare provedores DNS." },
    { de: 79, foto: "otimizar-armazenamento", cores: ["#0B5A6E", "#0C1E44"], narrativa: 5, texto: "06 / ARMAZENAMENTO — Limpeza transparente." },
    { de: 91, cores: fim, narrativa: null },
  ];
  const DURACAO_TROCA = 220;
  const DURACAO_TEXTO = 190;
  const DURACAO_NARR_SAIR = 180;
  const DURACAO_NARR_ENTRAR = 310;
  const DESLOC_NARR_LATERAL = 26;
  const DESLOC_NARR_SAIDA = 14;
  const DESLOC_NARR_COMPACTA = 10;
  const MEIO_TRANSICAO = 1.5;
  const HISTERESE = 0.65;
  const desacelerar = (t) => {
    const p = limitar(t, 0, 1);
    return 1 - Math.pow(1 - p, 3);
  };
  const lerHex = (hex) => [
    parseInt(hex.slice(1, 3), 16),
    parseInt(hex.slice(3, 5), 16),
    parseInt(hex.slice(5, 7), 16),
  ];
  const misturarRgb = (a, b, t) => [
    Math.round(a[0] + (b[0] - a[0]) * t),
    Math.round(a[1] + (b[1] - a[1]) * t),
    Math.round(a[2] + (b[2] - a[2]) * t),
  ];
  const rgbCss = (c) => `rgb(${c[0]} ${c[1]} ${c[2]})`;
  const coresPilar = () => {
    const b = botoesVariante.find((el) => el.getAttribute("aria-pressed") === "true") || botoesVariante[0];
    return [lerHex(b?.dataset.cor || azul[0]), lerHex(b?.dataset.corLuz || azul[1])];
  };
  const coresDaCena = (idx) => {
    const c = cenas[idx];
    return c?.cores ? [lerHex(c.cores[0]), lerHex(c.cores[1])] : coresPilar();
  };
  const limiarCena = (idx) => {
    if (idx <= 0) return { meio: 0, h: 0 };
    if (idx === cenas.length - 1) return { meio: 90.3, h: 0.45 };
    return { meio: cenas[idx].de + MEIO_TRANSICAO, h: HISTERESE };
  };

  const fotos = new Map();
  // O "?v=" das telas no index.html vale também para as que este script carrega: sem ele, o navegador mostraria as antigas por 30 dias.
  let marcaDasTelas = "";
  const sequencia = moldura && fundo && legenda && "decode" in Image.prototype &&
    Array.prototype.findLastIndex &&
    CSS.supports("color", "color-mix(in srgb, red, blue)") &&
    CSS.supports("mask-image", "linear-gradient(black, transparent)") && !navigator.connection?.saveData;
  if (sequencia) {
    for (const img of $$(".produto", moldura)) {
      const [arquivo, marca] = img.getAttribute("src").split("/").pop().split("?");
      const nome = arquivo.replace(".webp", "");
      if (marca) marcaDasTelas = "?" + marca;
      img.dataset.foto = nome;
      fotos.set(nome, { img, nome });
    }
    for (const { foto } of cenas) {
      if (!foto || fotos.has(foto)) continue;
      const img = new Image();
      img.alt = "";
      img.className = "interna";
      moldura.append(img);
      fotos.set(foto, { img, nome: foto });
    }
  }

  // Uma conclusão assíncrona só invalida a pose e acorda o loop sob demanda.
  let solicitarQuadro = () => {};
  function preparar(f) {
    if (!f || f.estado) return;
    f.estado = "carregando";
    if (!f.img.hasAttribute("src")) f.img.src = "img/telas/" + f.nome + ".webp" + marcaDasTelas;
    f.img.decode().then(() => {
      f.estado = "pronta";
    }, () => {
      f.estado = "falhou";
    }).finally(() => {
      if (viagem?.demo) viagem.ultima = null;
      solicitarQuadro();
    });
  }

  let baseCena, sobreCena;
  function camadas(base, sobre) {
    if (baseCena !== base) {
      baseCena?.img.classList.remove("base-cena");
      base?.img.classList.add("base-cena");
      baseCena = base;
    }
    if (sobreCena !== sobre) {
      sobreCena?.img.classList.remove("fusao");
      sobre?.img.classList.add("fusao");
      sobreCena = sobre;
    }
  }

  // Estado da máquina de cenas: cenaEstavel (índice) + transicaoCena (quando em curso)
  // + narrativa sincronizada no mesmo controlador e no mesmo loop rAF (Etapa 2.2)
  let cenaEstavel = null;
  let cenaPendente = null;
  let transicaoCena = null;
  let ultimoP = null;
  let coresVisuais = null;
  let narrativaExibida = null;
  let narrativaDesejada = null;
  let animNarrativa = null; // { fase: 'sair' | 'entrar', inicio: ms, duracao: ms, lado: 'esquerda'|'direita', deOp: number }

  function aplicarConteudoNarrativa(idx) {
    if (!narrativaEl) return;
    if (idx === null || !NARRATIVAS[idx]) {
      narrativaIdEl.textContent = "";
      narrativaTitEl.textContent = "";
      narrativaDescEl.textContent = "";
      narrativaEl.dataset.cena = "";
      return;
    }
    const n = NARRATIVAS[idx];
    narrativaEl.dataset.lado = n.lado;
    narrativaEl.dataset.cena = String(idx + 1);
    narrativaEl.style.setProperty("--cena-acento", n.acento);
    narrativaIdEl.textContent = n.id;
    narrativaTitEl.textContent = "";
    narrativaTitEl.append(document.createTextNode(n.tituloAntes));
    const em = document.createElement("em");
    em.textContent = n.tituloAcento;
    narrativaTitEl.append(em);
    narrativaDescEl.textContent = n.desc;
  }

  function pintarNarrativa(opId, dxId, dyId, opTit, dxTit, dyTit, opDesc, dxDesc, dyDesc) {
    if (!narrativaEl) return;
    const aplicarNo = (el, op, dx, dy) => {
      el.style.opacity = op.toFixed(4);
      el.style.transform = Math.abs(dx) < 0.05 && Math.abs(dy) < 0.05
        ? "none"
        : `translate3d(${dx.toFixed(2)}px, ${dy.toFixed(2)}px, 0)`;
    };
    aplicarNo(narrativaIdEl, opId, dxId, dyId);
    aplicarNo(narrativaTitEl, opTit, dxTit, dyTit);
    aplicarNo(narrativaDescEl, opDesc, dxDesc, dyDesc);
  }

  function limparNarrativa() {
    narrativaExibida = null;
    narrativaDesejada = null;
    animNarrativa = null;
    if (!narrativaEl) return;
    aplicarConteudoNarrativa(null);
    pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
  }

  function sincronizarNarrativa(alvoNarr, agora, imediato = false) {
    if (!narrativaEl) return;
    if (alvoNarr === narrativaDesejada) {
      if (imediato && animNarrativa) {
        narrativaExibida = alvoNarr;
        animNarrativa = null;
        aplicarConteudoNarrativa(alvoNarr);
        if (alvoNarr === null) pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
        else pintarNarrativa(1, 0, 0, 1, 0, 0, 1, 0, 0);
      }
      return;
    }
    narrativaDesejada = alvoNarr;

    if (imediato) {
      narrativaExibida = alvoNarr;
      animNarrativa = null;
      aplicarConteudoNarrativa(alvoNarr);
      if (alvoNarr === null) pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
      else pintarNarrativa(1, 0, 0, 1, 0, 0, 1, 0, 0);
      return;
    }

    // Se já não há narrativa visível, entra diretamente na nova narrativa (sem atraso de saída)
    if (narrativaExibida === null) {
      if (alvoNarr === null) {
        animNarrativa = null;
        pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
        return;
      }
      narrativaExibida = alvoNarr;
      aplicarConteudoNarrativa(alvoNarr);
      animNarrativa = { fase: "entrar", inicio: agora, duracao: DURACAO_NARR_ENTRAR, lado: NARRATIVAS[alvoNarr].lado };
      return;
    }

    // Se reverteu de volta para a narrativa que estava saindo, retoma a entrada sem flash
    if (animNarrativa?.fase === "sair" && alvoNarr === narrativaExibida) {
      const opAtual = parseFloat(narrativaTitEl.style.opacity || "0");
      const progresso = limitar(opAtual, 0, 1);
      animNarrativa = {
        fase: "entrar",
        inicio: agora - progresso * DURACAO_NARR_ENTRAR * 0.65,
        duracao: DURACAO_NARR_ENTRAR,
        lado: NARRATIVAS[alvoNarr].lado,
      };
      return;
    }

    // Há uma narrativa visível (ou entrando): realiza saída suave rápida e então entra na final
    const opAtual = parseFloat(narrativaTitEl.style.opacity || "1");
    if (opAtual <= 0.04) {
      narrativaExibida = alvoNarr;
      aplicarConteudoNarrativa(alvoNarr);
      if (alvoNarr === null) {
        animNarrativa = null;
        pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
      } else {
        animNarrativa = { fase: "entrar", inicio: agora, duracao: DURACAO_NARR_ENTRAR, lado: NARRATIVAS[alvoNarr].lado };
      }
      return;
    }
    animNarrativa = {
      fase: "sair",
      inicio: agora,
      duracao: Math.max(95, Math.round(DURACAO_NARR_SAIR * opAtual)),
      lado: NARRATIVAS[narrativaExibida].lado,
      deOp: opAtual,
    };
  }

  function atualizarAnimacaoNarrativa(agora) {
    if (!narrativaEl) return;
    if (!animNarrativa) {
      if (narrativaExibida !== null) pintarNarrativa(1, 0, 0, 1, 0, 0, 1, 0, 0);
      else pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
      return;
    }
    const modoLateral = narrativaEl.dataset.modo === "lateral";
    const a = animNarrativa;
    const decorrido = Math.max(0, agora - a.inicio);

    if (a.fase === "sair") {
      const t = limitar(decorrido / a.duracao, 0, 1);
      const e = suave(t);
      const op = a.deOp * (1 - e);
      const dir = a.lado === "esquerda" ? -1 : 1;
      const dx = modoLateral ? dir * DESLOC_NARR_SAIDA * e : 0;
      const dy = modoLateral ? 0 : -DESLOC_NARR_COMPACTA * 0.6 * e;
      pintarNarrativa(op, dx, dy, op, dx, dy, op, dx, dy);
      if (t >= 1) {
        narrativaExibida = narrativaDesejada;
        aplicarConteudoNarrativa(narrativaExibida);
        if (narrativaExibida === null) {
          animNarrativa = null;
          pintarNarrativa(0, 0, 0, 0, 0, 0, 0, 0, 0);
        } else {
          animNarrativa = {
            fase: "entrar",
            inicio: agora,
            duracao: DURACAO_NARR_ENTRAR,
            lado: NARRATIVAS[narrativaExibida].lado,
          };
          const dirN = animNarrativa.lado === "esquerda" ? -1 : 1;
          const dx0 = modoLateral ? dirN * DESLOC_NARR_LATERAL : 0;
          const dy0 = modoLateral ? 0 : DESLOC_NARR_COMPACTA;
          pintarNarrativa(0, dx0, dy0, 0, dx0, dy0, 0, dx0, dy0);
        }
      }
      return;
    }

    // Fase "entrar": ritmo coordenado com pequeno escalonamento (0 ms / 45 ms / 90 ms)
    const dir = a.lado === "esquerda" ? -1 : 1;
    const baseDx = modoLateral ? dir * DESLOC_NARR_LATERAL : 0;
    const baseDy = modoLateral ? 0 : DESLOC_NARR_COMPACTA;
    const curvaItem = (atraso, dur) => desacelerar((decorrido - atraso) / dur);
    const eId = curvaItem(0, 200);
    const eTit = curvaItem(45, 220);
    const eDesc = curvaItem(90, 220);
    pintarNarrativa(
      eId, baseDx * (1 - eId), baseDy * (1 - eId),
      eTit, baseDx * (1 - eTit), baseDy * (1 - eTit),
      eDesc, baseDx * (1 - eDesc), baseDy * (1 - eDesc)
    );
    if (decorrido >= a.duracao) {
      animNarrativa = null;
      pintarNarrativa(1, 0, 0, 1, 0, 0, 1, 0, 0);
    }
  }

  function limparTransicaoCss() {
    if (!moldura) return;
    moldura.style.setProperty("--base-op", "1");
    moldura.style.setProperty("--mistura", "0");
  }

  function encerrarCena() {
    transicaoCena = null;
    cenaEstavel = null;
    cenaPendente = null;
    ultimoP = null;
    coresVisuais = null;
    limparNarrativa();
    if (!baseCena && !viajante?.classList.contains("em-cena")) return;
    camadas();
    limparTransicaoCss();
    fundo.classList.remove("visivel");
    legenda.textContent = "";
    legenda.style.opacity = "0";
    viajante.classList.remove("em-cena");
    moldura.removeAttribute("role");
    moldura.removeAttribute("aria-label");
  }

  const intervalo = (p, a, b) => suave((p - a) / (b - a));
  const pulso = (p, a, b, c, d) => intervalo(p, a, b) * (1 - intervalo(p, c, d));

  function cenaMaisProxima(p) {
    let idx = 0;
    for (let k = 1; k < cenas.length; k++) {
      if (p >= limiarCena(k).meio) idx = k;
    }
    return idx;
  }

  function resolverCenaAlvo(p, referencia) {
    if (referencia === null) return cenaMaisProxima(p);
    let idx = referencia;
    while (idx + 1 < cenas.length) {
      const { meio, h } = limiarCena(idx + 1);
      if (p >= meio + h) idx++;
      else break;
    }
    while (idx > 0) {
      const { meio, h } = limiarCena(idx);
      if (p <= meio - h) idx--;
      else break;
    }
    return idx;
  }

  function fotoResolvida(idx, inicial) {
    const alvo = cenas[idx]?.foto ? fotos.get(cenas[idx].foto) : inicial;
    preparar(alvo);
    if (alvo.estado === "pronta") return { foto: alvo, pronta: true };
    if (alvo.estado === "falhou") {
      for (let k = idx - 1; k >= 0; k--) {
        const outra = cenas[k]?.foto ? fotos.get(cenas[k].foto) : inicial;
        preparar(outra);
        if (outra.estado === "pronta") return { foto: outra, pronta: true };
        if (outra.estado !== "falhou") return { foto: baseCena || inicial, pronta: false };
      }
      return { foto: inicial, pronta: inicial.estado === "pronta" };
    }
    return { foto: baseCena || inicial, pronta: false };
  }

  function atualizarZoomFoco(p, emTrocaFoto) {
    const nota = pulso(p, 14, 17, 19, 22);
    const uso = pulso(p, 19, 22, 24, 27);
    const jogo = pulso(p, 44, 47, 50, 54);
    const conexao = pulso(p, 57, 60, 63, 67);
    const ganho = .018 * nota + .021 * uso + .017 * jogo + .02 * conexao;
    const zoom = emTrocaFoto ? 1 : Math.min(viagem.limiteZoom, 1 + ganho);
    moldura.style.setProperty("--zoom", zoom.toFixed(5));
    moldura.style.setProperty("--foco-y", (10 + 45 * uso + 36 * conexao).toFixed(2) + "%");
  }

  function iniciarTransicao(deIdx, paraIdx, inicial, agora) {
    const resPara = fotoResolvida(paraIdx, inicial);
    if (!resPara.pronta) return false;
    const resDe = fotoResolvida(deIdx, inicial);
    const fotoDe = baseCena && baseCena.estado === "pronta" ? baseCena : resDe.foto;
    const fotoPara = resPara.foto;
    const coresDe = coresVisuais ? [coresVisuais[0].slice(), coresVisuais[1].slice()] : coresDaCena(deIdx);
    const coresPara = coresDaCena(paraIdx);
    const textoDe = legenda.textContent || "";
    const textoPara = cenas[paraIdx]?.texto || "";

    const mesmaFoto = fotoDe === fotoPara;
    transicaoCena = {
      tipo: mesmaFoto ? "texto" : "troca",
      deIdx,
      paraIdx,
      fotoBase: fotoDe,
      fotoSobre: mesmaFoto ? null : fotoPara,
      coresA: coresDe,
      coresB: coresPara,
      textoA: textoDe,
      textoB: textoPara,
      progresso: 0,
      alvo: 1,
      duracao: mesmaFoto ? DURACAO_TEXTO : DURACAO_TROCA,
      ultimoTempo: agora,
    };
    return true;
  }

  function aplicarEstadoCena(p, inicial, agora, saltoImediato = false) {
    const envFundo = pulso(p, 5.5, 12, 91, 93.8);
    fundo.style.opacity = envFundo.toFixed(4);
    fundo.classList.add("visivel");

    if (transicaoCena) {
      const tr = transicaoCena;
      const dtMs = Math.min(48, Math.max(0, agora - tr.ultimoTempo));
      tr.ultimoTempo = agora;
      const passo = dtMs / tr.duracao;
      if (tr.alvo === 1) tr.progresso = Math.min(1, tr.progresso + passo);
      else tr.progresso = Math.max(0, tr.progresso - passo);

      const u = tr.progresso;
      const e = tr.alvo === 1 ? desacelerar(u) : 1 - desacelerar(1 - u);
      const cor0 = misturarRgb(tr.coresA[0], tr.coresB[0], e);
      const cor1 = misturarRgb(tr.coresA[1], tr.coresB[1], e);
      coresVisuais = [cor0, cor1];
      fundo.style.setProperty("--tom", rgbCss(cor0));
      fundo.style.setProperty("--luz", rgbCss(cor1));

      if (tr.tipo === "troca") {
        camadas(tr.fotoBase, tr.fotoSobre);
        // Troca limpa sobre a superfície escura do app: reduz a captura anterior
        // antes de consolidar a próxima, evitando textos duplos ou fantasmas.
        const baseOp = u < 0.56 ? 1 - suave(u / 0.56) : 0;
        const fusaoOp = u <= 0.24 ? 0 : Math.pow(desacelerar((u - 0.24) / 0.76), 0.92);
        moldura.style.setProperty("--base-op", baseOp.toFixed(5));
        moldura.style.setProperty("--mistura", fusaoOp.toFixed(5));
        atualizarZoomFoco(p, true);
      } else {
        camadas(tr.fotoBase, null);
        limparTransicaoCss();
        atualizarZoomFoco(p, false);
      }

      const idxDestino = tr.alvo === 1 ? tr.paraIdx : tr.deIdx;
      sincronizarNarrativa(cenas[idxDestino]?.narrativa ?? null, agora, false);
      atualizarAnimacaoNarrativa(agora);
      viajante.classList.add("em-cena");

      if ((tr.alvo === 1 && u >= 1) || (tr.alvo === 0 && u <= 0)) {
        const finalIdx = tr.alvo === 1 ? tr.paraIdx : tr.deIdx;
        const finalFoto = tr.alvo === 1 ? (tr.fotoSobre || tr.fotoBase) : tr.fotoBase;
        cenaEstavel = finalIdx;
        transicaoCena = null;
        camadas(finalFoto, null);
        limparTransicaoCss();
        const coresFinais = coresDaCena(finalIdx);
        coresVisuais = coresFinais;
        fundo.style.setProperty("--tom", rgbCss(coresFinais[0]));
        fundo.style.setProperty("--luz", rgbCss(coresFinais[1]));
        sincronizarNarrativa(cenas[finalIdx]?.narrativa ?? null, agora, false);
        atualizarAnimacaoNarrativa(agora);
        atualizarZoomFoco(p, false);
        const desc = cenas[finalIdx]?.texto || finalFoto.img.alt || cenas.find((c) => c.foto === finalFoto.nome)?.texto;
        if (desc && moldura.getAttribute("aria-label") !== desc) {
          moldura.setAttribute("role", "img");
          moldura.setAttribute("aria-label", desc);
        }
      }
      return;
    }

    // Estado estável (somente uma captura visível e 100% opaca + narrativa sincronizada)
    const idx = cenaEstavel ?? 0;
    const res = fotoResolvida(idx, inicial);
    if (!res.pronta && !baseCena) return;
    const fotoAtiva = res.pronta ? res.foto : baseCena;
    camadas(fotoAtiva, null);
    limparTransicaoCss();
    viajante.classList.add("em-cena");
    atualizarZoomFoco(p, false);

    const coresAtuais = coresDaCena(idx);
    coresVisuais = coresAtuais;
    fundo.style.setProperty("--tom", rgbCss(coresAtuais[0]));
    fundo.style.setProperty("--luz", rgbCss(coresAtuais[1]));

    const narrAlvo = res.pronta ? (cenas[idx]?.narrativa ?? null) : null;
    sincronizarNarrativa(narrAlvo, agora, saltoImediato);
    atualizarAnimacaoNarrativa(agora);

    const descricao = (res.pronta && cenas[idx]?.texto) || fotoAtiva.img.alt || cenas.find((c) => c.foto === fotoAtiva.nome)?.texto;
    if (descricao && moldura.getAttribute("aria-label") !== descricao) {
      moldura.setAttribute("role", "img");
      moldura.setAttribute("aria-label", descricao);
    }
  }

  function mostrarCena(p, subindo, agora) {
    if (p <= 5.5 || p >= 93.8) {
      encerrarCena();
      return;
    }

    const inicial = fotos.get($(".produto.ativo", moldura).dataset.foto);
    preparar(inicial);

    // Pré-carrega vizinhas para evitar atraso de decodificação em qualquer direção.
    const proximo = cenaMaisProxima(p);
    for (const d of [0, subindo ? -1 : 1, subindo ? 1 : -1, subindo ? -2 : 2]) {
      const viz = cenas[proximo + d];
      if (viz?.foto) preparar(fotos.get(viz.foto));
    }

    const saltoGrande = ultimoP === null || Math.abs(p - ultimoP) > 22;
    ultimoP = p;

    // Referência atual para histerese (ou alvo da transição em andamento)
    const refIdx = transicaoCena
      ? (transicaoCena.alvo === 1 ? transicaoCena.paraIdx : transicaoCena.deIdx)
      : cenaEstavel;

    if (cenaEstavel === null && !transicaoCena) {
      // Primeira entrada na demonstração ou recarregamento no meio da página:
      // consolida diretamente na cena coerente sem fusão intermediária.
      const alvoInicial = cenaMaisProxima(p);
      const res = fotoResolvida(alvoInicial, inicial);
      if (res.pronta) {
        cenaEstavel = alvoInicial;
        cenaPendente = null;
        aplicarEstadoCena(p, inicial, agora, saltoGrande);
      } else {
        cenaPendente = alvoInicial;
      }
      return;
    }

    const alvoBase = saltoGrande ? cenaMaisProxima(p) : resolverCenaAlvo(p, refIdx);
    const alvoIdx = cenaPendente !== null && alvoBase === cenaEstavel ? cenaPendente : alvoBase;

    if (transicaoCena) {
      const tr = transicaoCena;
      const destinoAtual = tr.alvo === 1 ? tr.paraIdx : tr.deIdx;
      if (alvoIdx !== destinoAtual) {
        if (alvoIdx === (tr.alvo === 1 ? tr.deIdx : tr.paraIdx)) {
          // Reversão no meio da transição: inverte continuamente do ponto visual atual, sem saltos.
          tr.alvo = tr.alvo === 1 ? 0 : 1;
          tr.ultimoTempo = agora;
          cenaPendente = null;
        } else {
          // Salto rápido para uma terceira cena: redireciona a partir do estado visual atual.
          const deVisual = tr.progresso >= 0.5 ? tr.paraIdx : tr.deIdx;
          if (iniciarTransicao(deVisual, alvoIdx, inicial, agora)) {
            cenaPendente = null;
          } else {
            cenaEstavel = deVisual;
            cenaPendente = alvoIdx;
            transicaoCena = null;
          }
        }
      }
    } else if (alvoIdx !== cenaEstavel) {
      if (iniciarTransicao(cenaEstavel, alvoIdx, inicial, agora)) {
        cenaPendente = null;
      } else {
        cenaPendente = alvoIdx;
      }
    } else {
      cenaPendente = null;
    }

    aplicarEstadoCena(p, inicial, agora);
  }

  function posicionarJanela(y, agora = performance.now()) {
    const v = viagem;
    const pos = limitar(y, 0, v.curso);
    const p = pos * 100 / v.curso;
    const mudouPos = pos !== v.ultima;
    if (!mudouPos) {
      if (v.demo && (transicaoCena || animNarrativa)) mostrarCena(p, false, agora);
      return;
    }
    const subindo = v.ultima !== undefined && pos < v.ultima;
    if (v.demo) mostrarCena(p, subindo, agora);
    v.ultima = pos;
    const frontal = v.demo ? intervalo(p, 0, 7) : suave(pos / (v.h * .32));
    const ampliar = v.demo ? intervalo(p, 4.5, 12) : suave((pos / v.h - .18) / .34);
    const trecho = v.demo ? limitar((p - 93.5) / 6.5, 0, 1)
      : limitar((pos - v.pico) / (v.curso - v.pico), 0, 1);
    const pousar = suave(trecho / .84);
    const largura = v.inicial + (v.maior - v.inicial) * ampliar + (v.final - v.maior) * pousar;
    // Antes do fim do sticky, acompanhar o destino na velocidade da página.
    const restante = v.curso - pos;
    const encaixe = suave(1 - restante / (v.demo ? v.curso * .045 : v.h * .22));
    const centroY = v.y + (v.centroDemoY - v.y) * frontal +
      (v.destinoY - v.centroDemoY) * pousar + restante * encaixe;
    // A origem da perspectiva aprovada fica 8% abaixo do centro da foto.
    const dy = centroY - v.y + .08 * (largura - v.inicial) / 1.6;
    viajante.style.setProperty("--janela-x", (v.dx * pousar).toFixed(3) + "px");
    viajante.style.setProperty("--janela-y", dy.toFixed(3) + "px");
    viajante.style.setProperty("--escala", (largura / v.inicial).toFixed(6));
    viajante.style.setProperty("--inclinacao", (1 - frontal).toFixed(5));
    viajante.classList.toggle("frontal", frontal === 1);
    apresenta.style.setProperty("--chegada", suave((trecho - .71) / .25).toFixed(4));
    if (pos > 0) {
      if (!pausasAtivas.has("viagem")) pausarArea("viagem");
    } else retomarArea("viagem");
  }

  function medirViagem() {
    if (!podeViajar) return;
    const h = innerHeight;
    const ativa = mqDesktopTopo.matches && movimento.matches && h >= 580;
    passagem.classList.toggle("com-viagem", ativa);
    viagem = null;
    if (!ativa) {
      encerrarCena();
      topo.style.removeProperty("--reserva");
      retomarArea("viagem");
      return;
    }

    // Medidas de layout, sem a animação inicial da vaga nem o 3D do viajante.
    const origem = getComputedStyle(vaga);
    const inicial = parseFloat(origem.width);
    const inicioY = parseFloat(origem.top);
    const alvo = parada.getBoundingClientRect();
    const topoApresenta = apresenta.getBoundingClientRect().top;
    const centroLocal = alvo.top + alvo.height / 2 - topoApresenta;
    const destinoY = Math.max(h * .52, centroLocal);
    const demo = sequencia && inicial > 0 && alvo.width > 0;
    // Percurso calibrado (Etapa 2): leitura confortável das 6 cenas sem vazios prolongados.
    const curso = demo ? Math.round(h * (h <= 770 ? 2.85 : 3.25))
      : topoApresenta + scrollY + centroLocal - destinoY;
    if (!inicial || !alvo.width || curso <= h * .52) {
      passagem.classList.remove("com-viagem");
      encerrarCena();
      topo.style.removeProperty("--reserva");
      retomarArea("viagem");
      return;
    }
    const nativa = 1600 / devicePixelRatio;
    const maiorBase = Math.min(innerWidth * .76, (h - 192) * 1.6, 1280,
      demo ? Math.max(inicial, nativa) : Infinity);
    const clientW = document.documentElement.clientWidth;
    let maior = maiorBase;
    let centroDemoY = h * .52;
    if (demo && narrativaEl) {
      const ladoBase = Math.floor((clientW - maiorBase) / 2);
      if (ladoBase < 286) {
        // Redução responsiva moderada (<= 12%) apenas na janela ampliada da demonstração
        // para habilitar narrativa lateral em notebooks (ex.: 1600x900, 1536x864) ou
        // dar respiro confortável à legenda inferior refinada (ex.: 1366x768, 1280x720).
        const larguraParaLateral = clientW - 572;
        const redLateral = (maiorBase - larguraParaLateral) / maiorBase;
        if (h >= 620 && larguraParaLateral >= 860 && redLateral > 0 && redLateral <= 0.12) {
          maior = Math.max(inicial, larguraParaLateral);
        } else {
          const livreBase = h - (h * .52 + maiorBase / 3.2);
          if (livreBase < 104) {
            const fatorComp = livreBase < 86 ? 0.95 : 1;
            maior = Math.max(inicial, maiorBase * fatorComp);
            centroDemoY = Math.max(100 + maior / 3.2, h * .49);
          }
        }
      }
    }
    if (demo) {
      // A apresentação já ocupa parte do caminho. Só reservar o que falta.
      const reserva = curso + destinoY - centroLocal - topo.offsetHeight;
      topo.style.setProperty("--reserva", reserva + "px");
      const janelaBaixo = Math.round(centroDemoY + maior / 3.2);
      fundo.style.setProperty("--linha-legenda", Math.round(janelaBaixo + h * .026) + "px");
      if (narrativaEl) {
        // Cálculo real do espaço livre considerando clientWidth (sem barra de rolagem)
        // e dimensões efetivas da janela ampliada (Etapas 2.2 e 2.2.1).
        const ladoDisponivel = Math.floor((clientW - maior) / 2);
        const espacoInferior = h - janelaBaixo;
        if (ladoDisponivel >= 286 && h >= 620) {
          const gap = Math.round(limitar(ladoDisponivel * .085, 24, 52));
          const margemAlvo = Math.round(limitar(ladoDisponivel * .11, 32, 48));
          const larguraNarr = Math.min(320, Math.round(ladoDisponivel - gap - margemAlvo));
          const winLeft = Math.round((clientW - maior) / 2);
          const winRight = winLeft + Math.round(maior);
          narrativaEl.dataset.modo = "lateral";
          narrativaEl.style.setProperty("--narr-w", larguraNarr + "px");
          narrativaEl.style.setProperty("--narr-esq", Math.max(32, winLeft - gap - larguraNarr) + "px");
          narrativaEl.style.setProperty("--narr-dir", (winRight + gap) + "px");
          narrativaEl.style.setProperty("--narr-y", Math.round(centroDemoY) + "px");
        } else {
          narrativaEl.dataset.modo = espacoInferior >= 72 ? "compacta" : "minima";
          narrativaEl.style.setProperty("--narr-base-y", janelaBaixo + "px");
          narrativaEl.style.setProperty("--narr-comp-w", Math.round(maior) + "px");
        }
      }
    }
    viagem = {
      h, curso, inicial, final: alvo.width, pico: h * .52,
      demo, maior, centroDemoY, dpr: devicePixelRatio, limiteZoom: Math.max(1, nativa / maior),
      dx: alvo.left + alvo.width / 2 - (parseFloat(origem.left) + inicial / 2),
      y: inicioY + parseFloat(origem.height) / 2, destinoY,
    };
    vaga.style.setProperty("--inicio-y", inicioY + "px");
    vaga.style.setProperty("--curso", curso + "px");
    transicaoCena = null;
    cenaEstavel = null;
    cenaPendente = null;
    ultimoP = null;
    coresVisuais = null;
    limparNarrativa();
    posicionarJanela(scrollY);
  }
  aoTrocarVariante = () => {
    if (!viagem?.demo) return;
    if (scrollY <= 5 || cenaEstavel === 0) {
      viagem.ultima = null;
      if (scrollY <= 5) encerrarCena();
      solicitarQuadro();
    }
  };

  function medirRola() {
    medirViagem();
    if (pular) pular.hidden = !viagem?.demo;
    medirDestaque();
    medidas = alvosRola.map((el) => ({ el, top: topoNaPagina(el), h: el.offsetHeight || 1, p: -1, e: -1 }));
    alturaTopo = topo ? topo.offsetHeight : innerHeight;
    alturaDoc = document.documentElement.scrollHeight;
    if (vaga) {
      const csV = getComputedStyle(vaga);
      vagaCaixa = {
        esq: parseFloat(csV.left) || 0,
        topo: (topo ? topoNaPagina(topo) : 0) + (parseFloat(csV.top) || 0),
        largura: parseFloat(csV.width) || 1,
        altura: parseFloat(csV.height) || 1,
      };
    } else vagaCaixa = null;
    if (!mqDesktopTopo.matches || !movimento.matches) definirLateraisInertes(false);
    solicitarQuadro();
  }
  medirRola();
  movimento.addEventListener("change", medirRola);
  addEventListener("pageshow", medirRola);
  addEventListener("resize", medirRola);
  addEventListener("load", medirRola);
  if (document.fonts?.ready) document.fonts.ready.then(medirRola);
  if ("ResizeObserver" in window) new ResizeObserver(() => medirRola()).observe(document.body);

  // O ponteiro só define o alvo (zero leitura de layout no pointermove).
  // A trajetória, a profundidade 3D, a iluminação e o parallax em 3 planos
  // correm no mesmo quadro sob demanda, sem loops extras nem CPU em repouso.
  const DURACAO_REPOUSO_MOUSE = 420;
  let mxAlvo = 0, myAlvo = 0, jxAlvo = 0, jyAlvo = 0, jAtivoAlvo = 0, luzAlvo = 0;
  let mx = 0, my = 0, mxMed = 0, myMed = 0, mxLonge = 0, myLonge = 0;
  let jx = 0, jy = 0, jAtivo = 0, luzForca = 0;
  let retornoMouse = null; // { inicio, de: { mx,my,mxMed,myMed,mxLonge,myLonge,jx,jy,jAtivo,luzForca } }

  function apontar(nx, ny, njx, njy, njAtivo, nluz) {
    retornoMouse = null;
    if (nx === mxAlvo && ny === myAlvo && njx === jxAlvo && njy === jyAlvo &&
        njAtivo === jAtivoAlvo && nluz === luzAlvo) return;
    mxAlvo = nx; myAlvo = ny;
    jxAlvo = njx; jyAlvo = njy;
    jAtivoAlvo = njAtivo; luzAlvo = nluz;
    solicitarQuadro();
  }
  function iniciarRetornoMouse(imediato = false) {
    mxAlvo = myAlvo = jxAlvo = jyAlvo = jAtivoAlvo = luzAlvo = 0;
    if (imediato) {
      retornoMouse = null;
      mx = my = mxMed = myMed = mxLonge = myLonge = jx = jy = jAtivo = luzForca = 0;
      solicitarQuadro();
      return;
    }
    const jaZerado = Math.abs(mx) < 0.0005 && Math.abs(my) < 0.0005 &&
      Math.abs(mxLonge) < 0.0005 && Math.abs(myLonge) < 0.0005 &&
      Math.abs(jx) < 0.0005 && Math.abs(jy) < 0.0005 &&
      Math.abs(jAtivo) < 0.0005 && Math.abs(luzForca) < 0.0005;
    if (jaZerado) {
      retornoMouse = null;
      mx = my = mxMed = myMed = mxLonge = myLonge = jx = jy = jAtivo = luzForca = 0;
      return;
    }
    if (!retornoMouse) {
      retornoMouse = {
        inicio: performance.now(),
        de: { mx, my, mxMed, myMed, mxLonge, myLonge, jx, jy, jAtivo, luzForca },
      };
      solicitarQuadro();
    }
  }
  function soltarPonteiro(imediato = false) {
    iniciarRetornoMouse(imediato);
    topo?.classList.remove("com-mouse");
    for (const id of ["janela", "textos", "miniaturas"]) retomarArea(id + ":hover");
  }
  if (topo) {
    topo.addEventListener("pointermove", e => {
      if (!podeApontar(e) || !movimento.matches || !mqDesktopTopo.matches ||
          document.hidden || scrollY > alturaTopo * 0.35 ||
          viajante?.classList.contains("frontal")) return;
      if (!topo.classList.contains("com-mouse")) topo.classList.add("com-mouse");
      if (e.target.closest("button, a")) {
        iniciarRetornoMouse(false);
        return;
      }
      const cw = document.documentElement.clientWidth || 1;
      const x = limitar(2 * e.clientX / cw - 1, -1, 1);
      const y = limitar(2 * e.clientY / (innerHeight || 1) - 1, -1, 1);
      const sobreTexto = Boolean(e.target.closest(".topo-texto, .topo-lado"));
      let njx = x * (sobreTexto ? .22 : .42);
      let njy = y * (sobreTexto ? .22 : .42);
      let njAtivo = sobreTexto ? .12 : .28;
      if (vagaCaixa) {
        const yDoc = e.clientY + scrollY;
        const dentroJanela = e.clientX >= vagaCaixa.esq && e.clientX <= vagaCaixa.esq + vagaCaixa.largura &&
          yDoc >= vagaCaixa.topo && yDoc <= vagaCaixa.topo + vagaCaixa.altura;
        if (dentroJanela) {
          njx = limitar(2 * (e.clientX - vagaCaixa.esq) / vagaCaixa.largura - 1, -1, 1);
          njy = limitar(2 * (yDoc - vagaCaixa.topo) / vagaCaixa.altura - 1, -1, 1);
          njAtivo = 1;
        }
      }
      const ganhoEnv = sobreTexto ? .45 : 1;
      apontar(x * ganhoEnv, y * ganhoEnv, njx, njy, njAtivo, sobreTexto ? .55 : 1);
    }, { passive: true });
    topo.addEventListener("pointerleave", e => {
      if (e.pointerType === "mouse") soltarPonteiro(false);
    });
    addEventListener("keydown", () => iniciarRetornoMouse(false));
    addEventListener("pointerdown", e => {
      if (!podeApontar(e)) soltarPonteiro(true);
    }, { passive: true, capture: true });
    addEventListener("pointercancel", () => soltarPonteiro(false));
    addEventListener("blur", () => soltarPonteiro(true));
    document.addEventListener("visibilitychange", () => { if (document.hidden) soltarPonteiro(true); });
    apontadorFino.addEventListener("change", () => soltarPonteiro(true));
    mqDesktopTopo.addEventListener("change", () => soltarPonteiro(true));
    movimento.addEventListener("change", () => {
      soltarPonteiro(true);
    });
  }

  let yLiso = scrollY, yAnterior = scrollY, ultimo = performance.now();
  let rafId = 0;
  solicitarQuadro = () => {
    if (rafId) return;
    ultimo = performance.now();
    rafId = requestAnimationFrame(quadro);
  };
  addEventListener("scroll", solicitarQuadro, { passive: true });
  const escritos = new Map();
  const escrever = (el, nome, valor) => {
    const chave = nome;
    const mapa = escritos.get(el) || {};
    // A tolerância entre quadros não deve deixar opacidade ou resíduos nos extremos.
    const extremo = (nome === "--lateral-op" && (valor === 0 || valor === 1)) ||
      ((nome === "--mx" || nome === "--my" || nome === "--mx-med" || nome === "--my-med" ||
        nome === "--mx-longe" || nome === "--my-longe" || nome === "--jx" || nome === "--jy" ||
        nome === "--j-ativo" || nome === "--luz-forca") && valor === 0);
    if (mapa[chave] === valor || (!extremo && Math.abs(mapa[chave] - valor) < 0.0004)) return;
    mapa[chave] = valor; escritos.set(el, mapa);
    el.style.setProperty(nome, valor.toFixed(4));
  };

  function quadro(agora) {
    rafId = 0;
    const dt = Math.min(64, agora - ultimo);
    ultimo = agora;
    const k = 1 - Math.pow(1 - 0.13, dt / 16.67);   // suavização (inércia) independente da taxa de quadros
    const yReal = scrollY;
    yLiso += (yReal - yLiso) * k;
    if (Math.abs(yReal - yLiso) < 0.05) yLiso = yReal;
    const velocidade = yReal - yAnterior;
    yAnterior = yReal;
    const vh = innerHeight;

    // topo: rolagem (com deslocamento seguro + opacidade progressiva) e mouse
    if (topo) {
      if (yReal > 12 && !raiz.classList.contains("aberto")) raiz.classList.add("aberto");
      // Ao desativar a passagem, as laterais visíveis voltam a aceitar foco.
      const desktopTopo = mqDesktopTopo.matches && movimento.matches;
      // Ao mudar de monitor o DPR pode variar sem um evento de resize.
      if (viagem?.demo && viagem.dpr !== devicePixelRatio) medirViagem();
      if (viagem) posicionarJanela(yReal, agora);
      const foraDoTopo = yReal > alturaTopo * 0.35 || viajante?.classList.contains("frontal");
      if (!desktopTopo || !apontadorFino.matches || document.hidden) {
        mxAlvo = myAlvo = jxAlvo = jyAlvo = jAtivoAlvo = luzAlvo = 0;
        retornoMouse = null;
        mx = my = mxMed = myMed = mxLonge = myLonge = jx = jy = jAtivo = luzForca = 0;
      } else if (foraDoTopo) {
        if (!retornoMouse && (Math.abs(mx) >= 0.0005 || Math.abs(my) >= 0.0005 ||
            Math.abs(jx) >= 0.0005 || Math.abs(jy) >= 0.0005 || Math.abs(luzForca) >= 0.0005)) {
          iniciarRetornoMouse(false);
        }
        if (retornoMouse) {
          const t = limitar((agora - retornoMouse.inicio) / DURACAO_REPOUSO_MOUSE, 0, 1);
          const resto = 1 - desacelerar(t);
          const d = retornoMouse.de;
          mx = d.mx * resto; my = d.my * resto;
          mxMed = d.mxMed * resto; myMed = d.myMed * resto;
          mxLonge = d.mxLonge * resto; myLonge = d.myLonge * resto;
          jx = d.jx * resto; jy = d.jy * resto;
          jAtivo = d.jAtivo * resto; luzForca = d.luzForca * resto;
          if (t >= 1) {
            retornoMouse = null;
            mx = my = mxMed = myMed = mxLonge = myLonge = jx = jy = jAtivo = luzForca = 0;
          }
        }
      } else if (retornoMouse) {
        const t = limitar((agora - retornoMouse.inicio) / DURACAO_REPOUSO_MOUSE, 0, 1);
        const resto = 1 - desacelerar(t);
        const d = retornoMouse.de;
        mx = d.mx * resto; my = d.my * resto;
        mxMed = d.mxMed * resto; myMed = d.myMed * resto;
        mxLonge = d.mxLonge * resto; myLonge = d.myLonge * resto;
        jx = d.jx * resto; jy = d.jy * resto;
        jAtivo = d.jAtivo * resto; luzForca = d.luzForca * resto;
        if (t >= 1) {
          retornoMouse = null;
          mx = my = mxMed = myMed = mxLonge = myLonge = jx = jy = jAtivo = luzForca = 0;
        }
      } else {
        // Interpolação exponencial independente da taxa de atualização (60–240 Hz),
        // com 3 constantes de tempo distintas para sensação real de profundidade.
        const kPerto = 1 - Math.exp(-dt / 72);
        const kMed = 1 - Math.exp(-dt / 108);
        const kLonge = 1 - Math.exp(-dt / 150);
        const passo = (atual, alvo, f) => {
          const prox = atual + (alvo - atual) * f;
          return Math.abs(alvo - prox) < 0.0005 ? alvo : prox;
        };
        mx = passo(mx, mxAlvo, kPerto);
        my = passo(my, myAlvo, kPerto);
        mxMed = passo(mxMed, mxAlvo, kMed);
        myMed = passo(myMed, myAlvo, kMed);
        mxLonge = passo(mxLonge, mxAlvo, kLonge);
        myLonge = passo(myLonge, myAlvo, kLonge);
        jx = passo(jx, jxAlvo, kPerto);
        jy = passo(jy, jyAlvo, kPerto);
        jAtivo = passo(jAtivo, jAtivoAlvo, kMed);
        luzForca = passo(luzForca, luzAlvo, kMed);
      }
      escrever(topo, "--mx", mx);
      escrever(topo, "--my", my);
      escrever(topo, "--mx-med", mxMed);
      escrever(topo, "--my-med", myMed);
      escrever(topo, "--mx-longe", mxLonge);
      escrever(topo, "--my-longe", myLonge);
      escrever(topo, "--jx", jx);
      escrever(topo, "--jy", jy);
      escrever(topo, "--j-ativo", jAtivo);
      escrever(topo, "--luz-forca", luzForca);
      const yTopo = viagem ? yReal : yLiso;
      if (yTopo < alturaTopo * 1.3) {
        const h = limitar(yTopo / (alturaTopo * 0.95), 0, 1);
        const latOp = !desktopTopo ? 1 : viagem
          ? 1 - suave((h - .04) / .24)
          : limitar(1 - Math.max(0, h - 0.08) / 0.56, 0, 1);
        escrever(topo, "--h", h);
        escrever(topo, "--lateral-op", latOp);
        if (!desktopTopo || latOp >= LIMITE_MOSTRAR_LATERAL) definirLateraisInertes(false);
        else if (latOp <= LIMITE_OCULTAR_LATERAL) definirLateraisInertes(true);
      } else {
        escrever(topo, "--h", 1);
        escrever(topo, "--lateral-op", desktopTopo ? 0 : 1);
        definirLateraisInertes(desktopTopo);
      }
    }

    // cada elemento marcado: --p (passagem) e --e (entrada)
    for (const m of medidas) {
      const visto = yLiso + vh - m.top;
      if (visto < -240 || yLiso > m.top + m.h + 240) continue;
      escrever(m.el, "--p", limitar(visto / (vh + m.h), 0, 1));
      escrever(m.el, "--e", limitar(visto / Math.min(vh * 0.7, m.h * 0.9 + 1), 0, 1));
    }

    atualizarDestaque(yReal);

    // barra de progresso
    if (barra) barra.style.transform = `scaleX(${limitar(yReal / Math.max(1, alturaDoc - vh), 0, 1).toFixed(4)})`;

    // Loop sob demanda: mantém rAF ativo apenas enquanto há rolagem, transição de cena
    // ou amortecimento de ponteiro em curso (zero CPU em repouso).
    const precisaContinuar =
      Math.abs(yReal - yLiso) >= 0.05 ||
      Math.abs(velocidade) >= 0.05 ||
      retornoMouse !== null ||
      Math.abs(mxAlvo - mx) >= 0.0005 ||
      Math.abs(myAlvo - my) >= 0.0005 ||
      Math.abs(mxAlvo - mxMed) >= 0.0005 ||
      Math.abs(myAlvo - myMed) >= 0.0005 ||
      Math.abs(mxAlvo - mxLonge) >= 0.0005 ||
      Math.abs(myAlvo - myLonge) >= 0.0005 ||
      Math.abs(jxAlvo - jx) >= 0.0005 ||
      Math.abs(jyAlvo - jy) >= 0.0005 ||
      Math.abs(jAtivoAlvo - jAtivo) >= 0.0005 ||
      Math.abs(luzAlvo - luzForca) >= 0.0005 ||
      transicaoCena !== null ||
      animNarrativa !== null;
    if (precisaContinuar) rafId = requestAnimationFrame(quadro);
  }
  solicitarQuadro();
})();
