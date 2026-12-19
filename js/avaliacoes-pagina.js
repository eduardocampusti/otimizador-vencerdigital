/* Otimizador VencerDigital — Página completa /avaliacoes/ (Etapa F6) */
(() => {
  "use strict";

  const F = window.OtzFeedback;
  if (!F) return;

  F.iniciarEstruturaSubpagina();
  const mainEl = document.getElementById("conteudo-avaliacoes");
  F.renderizarFaixaDemo(mainEl);

  const retornoEl = document.getElementById("retorno-login");
  const resumoEl = document.getElementById("resumo-container");
  const regrasTxtEl = document.getElementById("regras-texto");
  const regrasMotivosEl = document.getElementById("regras-motivos");
  const listaEl = document.getElementById("lista-container");
  const pagEl = document.getElementById("paginacao-container");
  const filtrosBarra = document.getElementById("filtros-barra");
  const selectOrdem = document.getElementById("select-ordem");
  const btnComTexto = document.getElementById("filtro-com-texto");
  const painelCorpo = document.getElementById("painel-envio-corpo");
  const botoesTipo = [...document.querySelectorAll(".fb-tipo-btn")];

  const estado = {
    nota: "",
    ordem: "recentes",
    comTexto: false,
    pagina: 1,
    porPagina: 10,
    regras: F.REGRAS_PADRAO,
    resumo: null,
    provedores: [],
    sessao: null,
    minhaAvaliacao: null,
    editandoMinha: false,
    tipoAtual: location.hash === "#enviar-feedback" ? "sugestao" : "avaliacao",
    modoAvaliacao: "publica", // 'publica' | 'privada'
    idemAvaliacao: F.gerarIdempotencyKey(),
    idemFeedback: F.gerarIdempotencyKey(),
  };

  const retorno = F.lerRetornoLogin();
  if (retorno && retornoEl) {
    retornoEl.hidden = false;
    retornoEl.className = "fb-alerta " + (retorno.codigo === "cancelado" ? "fb-alerta-aviso" : "fb-alerta-erro");
    retornoEl.setAttribute("role", "alert");
    retornoEl.textContent = retorno.mensagem;
  }

  /* ---------- 1. Resumo, Regras e Lista Paginada ---------- */
  function renderizarRegras(regras) {
    if (regrasTxtEl && regras?.texto_regras) regrasTxtEl.textContent = regras.texto_regras;
    if (!regrasMotivosEl) return;
    regrasMotivosEl.textContent = "";
    const motivos = regras?.motivos || F.REGRAS_PADRAO.motivos;
    for (const m of motivos) {
      const li = document.createElement("li");
      li.textContent = m.mensagem_publica ? `${m.nome} — ${m.mensagem_publica}` : `${m.nome} (ocultada pela moderação)`;
      regrasMotivosEl.append(li);
    }
  }

  function renderizarResumoEsqueleto() {
    resumoEl.textContent = "";
    const card = document.createElement("div");
    card.className = "fb-resumo-card";
    card.setAttribute("aria-busy", "true");
    for (const [w, h, mt] of [["44%", 50, 0], ["72%", 16, 12], ["100%", 10, 22], ["100%", 10, 10], ["100%", 10, 10], ["100%", 10, 10], ["100%", 10, 10]]) {
      const d = document.createElement("div");
      d.className = "fb-esqueleto";
      d.style.cssText = `width:${w};height:${h}px;margin-top:${mt}px`;
      card.append(d);
    }
    resumoEl.append(card);
  }

  function renderizarListaEsqueleto() {
    listaEl.textContent = "";
    pagEl.textContent = "";
    const wrap = document.createElement("div");
    wrap.className = "fb-lista";
    wrap.setAttribute("aria-busy", "true");
    for (let i = 0; i < 3; i++) {
      const c = document.createElement("div");
      c.className = "fb-card";
      for (const [w, h, mt] of [["40%", 18, 0], ["94%", 14, 14], ["78%", 14, 8]]) {
        const d = document.createElement("div");
        d.className = "fb-esqueleto";
        d.style.cssText = `width:${w};height:${h}px;margin-top:${mt}px`;
        c.append(d);
      }
      wrap.append(c);
    }
    listaEl.append(wrap);
  }

  function renderizarResumo(resumo) {
    resumoEl.textContent = "";
    const card = document.createElement("div");
    card.className = "fb-resumo-card";

    if (!resumo || resumo.total === 0) {
      const h = document.createElement("h3");
      h.className = "fb-poucas-titulo";
      h.textContent = "Sem avaliações ainda";
      const p = document.createElement("p");
      p.className = "fb-poucas-aviso";
      p.textContent = "Ainda não há avaliações publicadas. Seja a primeira pessoa a contar sua experiência.";
      const a = document.createElement("a");
      a.className = "fb-btn fb-btn-primario";
      a.style.marginTop = "18px";
      a.href = "#avaliar";
      a.textContent = "Avaliar agora";
      card.append(h, p, a);
      resumoEl.append(card);
      return;
    }

    if (resumo.poucas || resumo.total < 5) {
      const h = document.createElement("h3");
      h.className = "fb-poucas-titulo";
      h.textContent = `${resumo.total} ${resumo.total === 1 ? "avaliação" : "avaliações"} até agora`;
      const p = document.createElement("p");
      p.className = "fb-poucas-aviso";
      p.textContent = "A média geral só é destacada a partir de 5 avaliações publicadas, seguindo a regra pública de transparência.";
      const a = document.createElement("a");
      a.className = "fb-btn fb-btn-primario";
      a.style.marginTop = "18px";
      a.href = "#avaliar";
      a.textContent = "Avaliar o Otimizador";
      card.append(h, p, a);
      resumoEl.append(card);
      return;
    }

    const topo = document.createElement("div");
    topo.className = "fb-media-topo";
    const num = document.createElement("div");
    num.className = "fb-media-numero";
    num.textContent = Number(resumo.media || 0).toFixed(1).replace(".", ",");
    const det = document.createElement("div");
    det.className = "fb-media-detalhe";
    const tot = document.createElement("p");
    tot.className = "fb-media-total";
    tot.textContent = `${resumo.total} avaliações publicadas`;
    det.append(F.criarEstrelasLeitura(resumo.media, { tamanho: 21, grande: true }), tot);
    topo.append(num, det);
    card.append(topo);

    const dist = document.createElement("div");
    dist.className = "fb-dist";
    for (let n = 5; n >= 1; n--) {
      const qtd = Number(resumo.distribuicao?.[String(n)] || 0);
      const pct = resumo.total > 0 ? Math.round((qtd / resumo.total) * 100) : 0;
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "fb-dist-linha" + (estado.nota === String(n) ? " ativo" : "");
      btn.setAttribute("aria-label", `Filtrar por ${n} ${n === 1 ? "estrela" : "estrelas"} (${qtd} ${qtd === 1 ? "avaliação" : "avaliações"}, ${pct}%)`);
      btn.setAttribute("aria-pressed", String(estado.nota === String(n)));
      btn.addEventListener("click", () => {
        estado.nota = estado.nota === String(n) ? "" : String(n);
        estado.pagina = 1;
        atualizarChipsFiltro();
        renderizarResumo(estado.resumo);
        carregarLista();
      });

      const rot = document.createElement("span");
      rot.className = "fb-dist-rotulo";
      rot.textContent = `${n} `;
      const st = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      st.setAttribute("viewBox", "0 0 24 24");
      st.setAttribute("width", "14");
      st.setAttribute("height", "14");
      st.setAttribute("aria-hidden", "true");
      const sp = document.createElementNS("http://www.w3.org/2000/svg", "path");
      sp.setAttribute("fill", "currentColor");
      sp.setAttribute("d", "M12 2.4l2.92 5.92 6.53.95-4.72 4.6 1.11 6.51L12 17.31 6.16 20.38l1.11-6.51-4.72-4.6 6.53-.95L12 2.4z");
      st.append(sp);
      rot.append(st);

      const trilha = document.createElement("span");
      trilha.className = "fb-dist-trilha";
      trilha.setAttribute("aria-hidden", "true");
      const barra = document.createElement("span");
      barra.className = "fb-dist-barra";
      barra.style.setProperty("--pct", pct + "%");
      trilha.append(barra);

      const qEl = document.createElement("span");
      qEl.className = "fb-dist-qtd";
      qEl.textContent = String(qtd);

      btn.append(rot, trilha, qEl);
      dist.append(btn);
    }
    card.append(dist);

    const cta = document.createElement("a");
    cta.className = "fb-btn fb-btn-primario";
    cta.style.cssText = "width:100%;margin-top:20px";
    cta.href = "#avaliar";
    cta.textContent = "Avaliar o Otimizador";
    card.append(cta);

    resumoEl.append(card);
    requestAnimationFrame(() => dist.classList.add("animado"));
  }

  function criarCartaoPublico(item) {
    const art = document.createElement("article");
    art.className = "fb-card";

    const topo = document.createElement("div");
    topo.className = "fb-card-topo";

    const autorBloco = document.createElement("div");
    autorBloco.className = "fb-autor-bloco";
    const nome = document.createElement("strong");
    nome.className = "fb-autor-nome";
    nome.textContent = item.autor?.nome || "Pessoa usuária";
    const origem = document.createElement("span");
    origem.className = "fb-origem" + (item.origem === "app" ? " app" : "");
    origem.textContent = F.rotuloOrigem(item.origem);
    autorBloco.append(nome, origem);

    topo.append(autorBloco, F.criarEstrelasLeitura(item.nota, { tamanho: 18 }));
    art.append(topo);

    const meta = document.createElement("div");
    meta.className = "fb-meta-data";
    const dt = document.createElement("span");
    dt.textContent = F.formatarData(item.criada_em);
    meta.append(dt);
    if (item.editada_em) {
      const ed = document.createElement("span");
      ed.textContent = `· Editada em ${F.formatarData(item.editada_em)}`;
      meta.append(ed);
    }
    if (item.origem === "app" && item.versao_app) {
      const ver = document.createElement("span");
      ver.textContent = `· versão ${item.versao_app} (informada pelo app)`;
      meta.append(ver);
    }
    art.append(meta);

    if (item.texto_removido) {
      const p = document.createElement("p");
      p.className = "fb-comentario-removido";
      const mot = F.buscarMotivo(item.texto_removido, estado.regras?.motivos);
      p.textContent = mot?.mensagem_publica || "Comentário removido pela moderação.";
      art.append(p);
    } else if (item.texto) {
      const p = document.createElement("p");
      p.className = "fb-comentario";
      p.textContent = item.texto;
      art.append(p);
    } else {
      const p = document.createElement("p");
      p.className = "fb-sem-comentario";
      p.textContent = "Avaliação publicada apenas com nota.";
      art.append(p);
    }

    if (item.resposta?.texto) {
      const resp = document.createElement("div");
      resp.className = "fb-resposta";
      const rTopo = document.createElement("div");
      rTopo.className = "fb-resposta-topo";
      const selo = document.createElement("span");
      selo.className = "fb-resposta-selo";
      selo.textContent = "Resposta da VencerDigital";
      const rData = document.createElement("span");
      rData.className = "fb-resposta-data";
      rData.textContent = item.resposta.editada_em
        ? `Editada em ${F.formatarData(item.resposta.editada_em)}`
        : F.formatarData(item.resposta.criada_em);
      rTopo.append(selo, rData);
      const rTxt = document.createElement("p");
      rTxt.className = "fb-resposta-texto";
      rTxt.textContent = item.resposta.texto;
      resp.append(rTopo, rTxt);
      art.append(resp);
    }
    return art;
  }

  function renderizarLista(dados) {
    listaEl.textContent = "";
    pagEl.textContent = "";
    const temFiltro = Boolean(estado.nota || estado.comTexto);

    if (!dados.itens || dados.itens.length === 0) {
      const box = document.createElement("div");
      box.className = "fb-estado-box";
      const h = document.createElement("h3");
      const p = document.createElement("p");
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      if (temFiltro) {
        h.textContent = "Nenhuma avaliação com esse filtro";
        p.textContent = "Não encontramos avaliações publicadas que correspondam aos filtros selecionados.";
        const limpar = document.createElement("button");
        limpar.type = "button";
        limpar.className = "fb-btn fb-btn-primario";
        limpar.textContent = "Limpar filtro";
        limpar.addEventListener("click", () => {
          estado.nota = "";
          estado.comTexto = false;
          estado.pagina = 1;
          atualizarChipsFiltro();
          if (estado.resumo) renderizarResumo(estado.resumo);
          carregarLista();
        });
        ac.append(limpar);
      } else {
        h.textContent = "Ainda não há avaliações publicadas";
        p.textContent = "Seja a primeira pessoa a avaliar o Otimizador VencerDigital.";
        const a = document.createElement("a");
        a.className = "fb-btn fb-btn-primario";
        a.href = "#avaliar";
        a.textContent = "Avaliar o Otimizador";
        ac.append(a);
      }
      box.append(h, p, ac);
      listaEl.append(box);
      return;
    }

    const wrap = document.createElement("div");
    wrap.className = "fb-lista";
    dados.itens.forEach((it) => wrap.append(criarCartaoPublico(it)));
    listaEl.append(wrap);

    if (dados.paginas > 1) {
      const nav = document.createElement("nav");
      nav.className = "fb-paginacao";
      nav.setAttribute("aria-label", "Paginação das avaliações");
      const info = document.createElement("span");
      info.className = "fb-paginacao-info";
      info.textContent = `Página ${dados.pagina} de ${dados.paginas} · ${dados.total} avaliações`;

      const btns = document.createElement("div");
      btns.className = "fb-paginacao-botoes";
      const ant = document.createElement("button");
      ant.type = "button";
      ant.className = "fb-btn fb-btn-secundario";
      ant.textContent = "Anterior";
      ant.disabled = dados.pagina <= 1;
      ant.addEventListener("click", () => {
        estado.pagina = Math.max(1, estado.pagina - 1);
        carregarLista();
        filtrosBarra?.scrollIntoView({ behavior: "smooth", block: "start" });
      });

      const prox = document.createElement("button");
      prox.type = "button";
      prox.className = "fb-btn fb-btn-secundario";
      prox.textContent = "Próxima";
      prox.disabled = dados.pagina >= dados.paginas;
      prox.addEventListener("click", () => {
        estado.pagina = Math.min(dados.paginas, estado.pagina + 1);
        carregarLista();
        filtrosBarra?.scrollIntoView({ behavior: "smooth", block: "start" });
      });

      btns.append(ant, prox);
      nav.append(info, btns);
      pagEl.append(nav);
    }
  }

  function renderizarErroLeitura(err) {
    resumoEl.textContent = "";
    listaEl.textContent = "";
    pagEl.textContent = "";
    const box = document.createElement("div");
    box.className = "fb-estado-box";
    box.setAttribute("role", "alert");
    const h = document.createElement("h3");
    h.textContent = "Não deu para carregar as avaliações agora";
    const p = document.createElement("p");
    p.textContent = err?.retryAfter
      ? `O serviço está temporariamente indisponível. Tente novamente em cerca de ${err.retryAfter} segundos.`
      : "Tente novamente em alguns instantes.";
    const ac = document.createElement("div");
    ac.className = "fb-estado-acoes";
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "fb-btn fb-btn-primario";
    retry.textContent = "Tentar de novo";
    retry.addEventListener("click", carregarPublico);
    ac.append(retry);
    box.append(h, p, ac);
    listaEl.append(box);
  }

  function atualizarChipsFiltro() {
    document.querySelectorAll("[data-filtro-nota]").forEach((btn) => {
      const ativo = btn.dataset.filtroNota === estado.nota;
      btn.classList.toggle("ativo", ativo);
      btn.setAttribute("aria-pressed", String(ativo));
    });
    if (btnComTexto) {
      btnComTexto.classList.toggle("ativo", estado.comTexto);
      btnComTexto.setAttribute("aria-pressed", String(estado.comTexto));
    }
  }

  async function carregarLista() {
    renderizarListaEsqueleto();
    try {
      const dados = await F.api.getAvaliacoes({
        pagina: estado.pagina,
        por_pagina: estado.porPagina,
        ordem: estado.ordem,
        nota: estado.nota || undefined,
        com_texto: estado.comTexto ? "1" : undefined,
      });
      renderizarLista(dados);
    } catch (err) {
      renderizarErroLeitura(err);
    }
  }

  async function carregarPublico() {
    renderizarResumoEsqueleto();
    renderizarListaEsqueleto();
    try {
      const [resumo, lista, regras] = await Promise.all([
        F.api.getResumo(),
        F.api.getAvaliacoes({
          pagina: estado.pagina,
          por_pagina: estado.porPagina,
          ordem: estado.ordem,
          nota: estado.nota || undefined,
          com_texto: estado.comTexto ? "1" : undefined,
        }),
        F.api.getRegras().catch(() => F.REGRAS_PADRAO),
      ]);
      estado.regras = regras;
      estado.resumo = resumo;
      renderizarRegras(regras);
      renderizarResumo(resumo);
      renderizarLista(lista);
    } catch (err) {
      renderizarErroLeitura(err);
    }
  }

  document.querySelectorAll("[data-filtro-nota]").forEach((btn) => {
    btn.addEventListener("click", () => {
      estado.nota = btn.dataset.filtroNota;
      estado.pagina = 1;
      atualizarChipsFiltro();
      if (estado.resumo) renderizarResumo(estado.resumo);
      carregarLista();
    });
  });
  btnComTexto?.addEventListener("click", () => {
    estado.comTexto = !estado.comTexto;
    estado.pagina = 1;
    atualizarChipsFiltro();
    carregarLista();
  });
  selectOrdem?.addEventListener("change", () => {
    estado.ordem = selectOrdem.value;
    estado.pagina = 1;
    carregarLista();
  });

  /* ---------- 2. Painel de envio (Avaliação pública/privada + 4 tipos privados) ---------- */
  function criarBotaoGoogle(texto, voltar, reautenticar = false) {
    const a = document.createElement("a");
    a.className = "fb-btn fb-btn-google";
    a.href = F.urlEntrarGoogle(voltar, reautenticar);
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("aria-hidden", "true");
    const paths = [
      ["#EA4335", "M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"],
      ["#4285F4", "M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"],
      ["#FBBC05", "M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"],
      ["#34A853", "M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"],
    ];
    for (const [fill, d] of paths) {
      const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
      p.setAttribute("fill", fill);
      p.setAttribute("d", d);
      svg.append(p);
    }
    const span = document.createElement("span");
    span.textContent = texto;
    a.append(svg, span);

    if (F.MODO_EXEMPLO && F.demo) {
      a.addEventListener("click", async (e) => {
        e.preventDefault();
        await F.demo.simularLogin(reautenticar);
        F.avisarToast(reautenticar ? "Reautenticação simulada (modo demonstração)." : "Login Google simulado (modo demonstração).");
        await carregarSessaoEConta();
        renderizarPainelEnvio();
      });
    }
    return a;
  }

  function renderizarAvaliacaoPublica() {
    const frag = document.createDocumentFragment();
    const googleDisponivel = estado.provedores.includes("google");

    if (!estado.sessao?.logado) {
      const box = document.createElement("div");
      box.className = "fb-alerta fb-alerta-info";
      const p = document.createElement("p");
      p.style.margin = "0";
      p.textContent = googleDisponivel
        ? "Para publicar uma avaliação no site, entre com sua conta Google. O login serve apenas para garantir uma avaliação por conta — seu nome e foto do Google nunca são exibidos."
        : "O login com Google está indisponível neste momento. Você ainda pode enviar uma avaliação privada sem cadastro na opção acima.";
      box.append(p);
      frag.append(box);

      if (googleDisponivel) {
        frag.append(criarBotaoGoogle("Entrar com Google para avaliar", "/avaliacoes/"));
      }
      return frag;
    }

    // Usuário logado e já possui avaliação ativa
    if (estado.minhaAvaliacao && !estado.editandoMinha) {
      const m = estado.minhaAvaliacao;
      const box = document.createElement("div");
      box.className = "fb-card";
      box.style.boxShadow = "none";

      const topo = document.createElement("div");
      topo.className = "fb-card-topo";
      const tit = document.createElement("strong");
      tit.className = "fb-autor-nome";
      tit.textContent = `Sua avaliação ativa (${estado.sessao.usuario?.nome || "Sem nome"})`;
      topo.append(tit, F.criarEstrelasLeitura(m.nota, { tamanho: 18 }));
      box.append(topo);

      const st = document.createElement("p");
      st.className = "fb-alerta fb-alerta-info";
      st.style.margin = "14px 0 0";
      st.textContent = F.textoEstadoPublicacao(m, estado.regras?.motivos);
      box.append(st);

      if (m.texto) {
        const txt = document.createElement("p");
        txt.className = "fb-comentario";
        txt.textContent = m.texto;
        box.append(txt);
      }

      const erroAcao = document.createElement("div");
      erroAcao.hidden = true;
      erroAcao.style.marginTop = "14px";
      box.append(erroAcao);

      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";

      const btnEditar = document.createElement("button");
      btnEditar.type = "button";
      btnEditar.className = "fb-btn fb-btn-secundario";
      btnEditar.textContent = "Editar avaliação";
      btnEditar.addEventListener("click", () => {
        estado.editandoMinha = true;
        renderizarPainelEnvio();
      });

      const btnRetirar = document.createElement("button");
      btnRetirar.type = "button";
      btnRetirar.className = "fb-btn fb-btn-perigo";
      btnRetirar.textContent = "Tirar do ar";
      btnRetirar.addEventListener("click", async () => {
        btnRetirar.disabled = true;
        erroAcao.hidden = true;
        try {
          await F.api.deleteMinhaAvaliacao();
          estado.minhaAvaliacao = null;
          estado.sessao.tem_avaliacao = false;
          F.avisarToast("Sua avaliação foi retirada do ar.");
          await carregarPublico();
          renderizarPainelEnvio();
        } catch (err) {
          btnRetirar.disabled = false;
          erroAcao.hidden = false;
          erroAcao.className = "fb-alerta fb-alerta-erro";
          erroAcao.textContent = F.textoErroAmigavel(err);
          if (err.codigo === "reautenticar" && googleDisponivel) {
            const wrapBtn = document.createElement("div");
            wrapBtn.style.marginTop = "10px";
            wrapBtn.append(criarBotaoGoogle("Entrar novamente com Google", "/avaliacoes/", true));
            erroAcao.append(wrapBtn);
          }
        }
      });

      const linkConta = document.createElement("a");
      linkConta.className = "fb-btn fb-btn-sutil";
      linkConta.href = F.linkComExemplo("/minha-conta/");
      linkConta.textContent = "Gerenciar em Minha conta";

      ac.append(btnEditar, btnRetirar, linkConta);
      box.append(ac);
      frag.append(box);
      return frag;
    }

    // Formulário de nova avaliação pública (ou edição da avaliação ativa)
    const editando = Boolean(estado.minhaAvaliacao && estado.editandoMinha);
    const form = document.createElement("form");
    form.className = "fb-form";
    form.noValidate = true;

    const alertaGeral = document.createElement("div");
    alertaGeral.hidden = true;
    form.append(alertaGeral);

    // Estrelas obrigatórias
    const cNota = document.createElement("div");
    cNota.className = "fb-campo";
    const lNota = document.createElement("span");
    lNota.className = "fb-campo-rotulo";
    lNota.textContent = "Sua nota *";
    const stBox = document.createElement("div");
    const errNota = document.createElement("p");
    errNota.className = "fb-erro-campo";
    errNota.hidden = true;
    cNota.append(lNota, stBox, errNota);

    // Nome público (vazio em nova avaliação; exemplo em cinza "Ex.: Marina T.")
    const cNome = document.createElement("div");
    cNome.className = "fb-campo";
    const lNome = document.createElement("label");
    lNome.htmlFor = "aval-nome";
    lNome.textContent = "Nome público *";
    const inNome = document.createElement("input");
    inNome.id = "aval-nome";
    inNome.type = "text";
    inNome.className = "fb-input";
    inNome.maxLength = 40;
    inNome.placeholder = "Ex.: Marina T.";
    inNome.value = editando ? (estado.sessao.usuario?.nome || "") : "";
    const ajNome = document.createElement("span");
    ajNome.className = "fb-ajuda";
    ajNome.textContent = "De 2 a 40 caracteres. Não use e-mail, telefone ou links.";
    const errNome = document.createElement("p");
    errNome.className = "fb-erro-campo";
    errNome.hidden = true;
    cNome.append(lNome, inNome, ajNome, errNome);

    // Comentário (contador até 1.000)
    const cTxt = document.createElement("div");
    cTxt.className = "fb-campo";
    const lTxt = document.createElement("label");
    lTxt.htmlFor = "aval-texto";
    lTxt.textContent = "Seu comentário (opcional)";
    const taTxt = document.createElement("textarea");
    taTxt.id = "aval-texto";
    taTxt.className = "fb-textarea";
    taTxt.maxLength = 1000;
    taTxt.placeholder = "Conte como o Otimizador ajudou no trabalho, jogos, rede ou diagnóstico do seu PC...";
    taTxt.value = editando ? (estado.minhaAvaliacao.texto || "") : "";
    const contLinha = document.createElement("div");
    contLinha.className = "fb-contador-linha";
    const dicaTxt = document.createElement("span");
    dicaTxt.textContent = "Evite incluir dados pessoais no comentário.";
    const contEl = document.createElement("span");
    contEl.textContent = `${taTxt.value.length} / 1.000`;
    contLinha.append(dicaTxt, contEl);
    const errTxt = document.createElement("p");
    errTxt.className = "fb-erro-campo";
    errTxt.hidden = true;
    cTxt.append(lTxt, taTxt, contLinha, errTxt);

    // Prévia ao vivo antes do envio
    const previa = document.createElement("div");
    previa.className = "fb-previa";
    const pTit = document.createElement("p");
    pTit.className = "fb-previa-titulo";
    pTit.textContent = "Prévia de como aparecerá após a conferência";
    const pCorpo = document.createElement("div");
    previa.append(pTit, pCorpo);

    let notaEscolhida = editando ? estado.minhaAvaliacao.nota : null;
    const atualizarPrevia = () => {
      pCorpo.textContent = "";
      const top = document.createElement("div");
      top.className = "fb-card-topo";
      const ab = document.createElement("div");
      ab.className = "fb-autor-bloco";
      const nm = document.createElement("strong");
      nm.className = "fb-autor-nome";
      nm.textContent = inNome.value.trim() || "Seu nome público";
      const org = document.createElement("span");
      org.className = "fb-origem";
      org.textContent = "Enviada pelo site";
      ab.append(nm, org);
      top.append(ab, F.criarEstrelasLeitura(notaEscolhida || 0, { tamanho: 17 }));
      pCorpo.append(top);
      const tx = document.createElement("p");
      tx.className = taTxt.value.trim() ? "fb-comentario" : "fb-sem-comentario";
      tx.textContent = taTxt.value.trim() || "Avaliação publicada apenas com nota.";
      pCorpo.append(tx);
    };

    const seletor = F.montarSeletorEstrelas(stBox, {
      valorInicial: notaEscolhida || 0,
      opcional: false,
      onChange: (v) => { notaEscolhida = v; errNota.hidden = true; atualizarPrevia(); },
    });
    inNome.addEventListener("input", () => { errNome.hidden = true; atualizarPrevia(); });
    taTxt.addEventListener("input", () => {
      contEl.textContent = `${taTxt.value.length} / 1.000`;
      errTxt.hidden = true;
      atualizarPrevia();
    });
    atualizarPrevia();

    // Checkbox de autorização (desmarcada por padrão, obrigatório para publicar)
    let cbAuth = null;
    const errAuth = document.createElement("p");
    errAuth.className = "fb-erro-campo";
    errAuth.hidden = true;
    const acoes = document.createElement("div");
    acoes.className = "fb-estado-acoes";
    const btnEnviar = document.createElement("button");
    btnEnviar.type = "submit";
    btnEnviar.className = "fb-btn fb-btn-primario";
    btnEnviar.textContent = editando ? "Salvar alterações" : "Publicar avaliação";

    form.append(cNota, cNome, cTxt, previa);

    if (!editando) {
      const lblAuth = document.createElement("label");
      lblAuth.className = "fb-check";
      cbAuth = document.createElement("input");
      cbAuth.type = "checkbox";
      cbAuth.id = "aval-autorizo";
      const spAuth = document.createElement("span");
      spAuth.textContent = "Autorizo publicar esta avaliação com este nome.";
      lblAuth.append(cbAuth, spAuth);
      btnEnviar.disabled = true;
      cbAuth.addEventListener("change", () => {
        btnEnviar.disabled = !cbAuth.checked;
        errAuth.hidden = true;
      });
      form.append(lblAuth, errAuth);
    } else {
      const avEdit = document.createElement("p");
      avEdit.className = "fb-ajuda";
      avEdit.style.margin = "0";
      avEdit.textContent = "Ao salvar a edição, sua avaliação volta para conferência antes de retornar ao ar (limite de 5 edições por dia).";
      form.append(avEdit);
    }

    acoes.append(btnEnviar);
    if (editando) {
      const btnCanc = document.createElement("button");
      btnCanc.type = "button";
      btnCanc.className = "fb-btn fb-btn-secundario";
      btnCanc.textContent = "Cancelar";
      btnCanc.addEventListener("click", () => { estado.editandoMinha = false; renderizarPainelEnvio(); });
      acoes.append(btnCanc);
    }
    form.append(acoes);

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      errNota.hidden = errNome.hidden = errTxt.hidden = errAuth.hidden = alertaGeral.hidden = true;
      const nota = seletor.getValor();
      const nome = inNome.value.trim();
      const texto = taTxt.value.trim();
      let invalido = false;
      if (!nota) { errNota.textContent = "Escolha uma nota de 1 a 5 estrelas."; errNota.hidden = false; invalido = true; }
      const eNome = F.validarNomePublico(nome);
      if (eNome) { errNome.textContent = eNome; errNome.hidden = false; invalido = true; }
      if (texto.length > 1000) { errTxt.textContent = "O comentário pode ter no máximo 1.000 caracteres."; errTxt.hidden = false; invalido = true; }
      if (!editando && !cbAuth?.checked) { errAuth.textContent = "Marque a autorização para publicar."; errAuth.hidden = false; invalido = true; }
      if (invalido) return;

      btnEnviar.disabled = true;
      try {
        if (editando) {
          estado.minhaAvaliacao = await F.api.putMinhaAvaliacao({ nota, texto, nome });
          estado.editandoMinha = false;
        } else {
          await F.api.postAvaliacao({ nota, texto, nome, autorizo_publicar: true }, estado.idemAvaliacao);
          estado.idemAvaliacao = F.gerarIdempotencyKey();
          await carregarSessaoEConta();
        }
        painelCorpo.textContent = "";
        const ok = document.createElement("div");
        ok.className = "fb-alerta fb-alerta-sucesso";
        ok.setAttribute("role", "status");
        ok.textContent = "Avaliação recebida! Ela aparece no site depois de conferida pela equipe, normalmente em até 3 dias úteis.";
        painelCorpo.append(ok, renderizarAvaliacaoPublica());
        F.avisarToast("Avaliação enviada para conferência.");
      } catch (err) {
        btnEnviar.disabled = !editando && !cbAuth?.checked;
        if (err.codigo === "avaliacao_existente") {
          await carregarSessaoEConta();
          renderizarPainelEnvio();
          return;
        }
        if (err.campo === "nota") { errNota.textContent = F.textoErroAmigavel(err); errNota.hidden = false; }
        else if (err.campo === "nome") { errNome.textContent = F.textoErroAmigavel(err); errNome.hidden = false; }
        else if (err.campo === "texto") { errTxt.textContent = F.textoErroAmigavel(err); errTxt.hidden = false; }
        else {
          alertaGeral.hidden = false;
          alertaGeral.className = "fb-alerta fb-alerta-erro";
          alertaGeral.textContent = F.textoErroAmigavel(err);
        }
      }
    });

    frag.append(form);
    return frag;
  }

  function renderizarFeedbackPrivado(tipo) {
    const frag = document.createDocumentFragment();
    const aviso = document.createElement("div");
    aviso.className = "fb-alerta fb-alerta-info";
    aviso.textContent = tipo === "avaliacao"
      ? "Avaliação privada: chega diretamente à equipe sem exigir login e nunca é publicada no site."
      : `${F.ROTULOS_TIPO[tipo]}: envio privado, sem exigir login. Nunca é publicado automaticamente no site.`;
    frag.append(aviso);

    const form = document.createElement("form");
    form.className = "fb-form";
    form.noValidate = true;

    const alertaGeral = document.createElement("div");
    alertaGeral.hidden = true;
    form.append(alertaGeral);

    // Honeypot escondido por CSS (Contrato §10.3: nunca type="hidden")
    const hpWrap = document.createElement("div");
    hpWrap.className = "fb-hp-campo";
    hpWrap.setAttribute("aria-hidden", "true");
    const hpInput = document.createElement("input");
    hpInput.type = "text";
    hpInput.name = "_hp";
    hpInput.tabIndex = -1;
    hpInput.autocomplete = "off";
    hpWrap.append(hpInput);
    form.append(hpWrap);

    // Estrelas (obrigatórias em avaliação privada, opcionais nos demais 4 tipos)
    const notaObrig = tipo === "avaliacao";
    const cNota = document.createElement("div");
    cNota.className = "fb-campo";
    const lNota = document.createElement("span");
    lNota.className = "fb-campo-rotulo";
    lNota.textContent = notaObrig ? "Sua nota *" : "Nota (opcional)";
    const stBox = document.createElement("div");
    const errNota = document.createElement("p");
    errNota.className = "fb-erro-campo";
    errNota.hidden = true;
    const seletor = F.montarSeletorEstrelas(stBox, {
      valorInicial: 0,
      opcional: !notaObrig,
      onChange: () => { errNota.hidden = true; },
    });
    cNota.append(lNota, stBox, errNota);

    // Mensagem
    const cTxt = document.createElement("div");
    cTxt.className = "fb-campo";
    const lTxt = document.createElement("label");
    lTxt.htmlFor = "priv-texto";
    lTxt.textContent = notaObrig ? "Seu comentário (opcional)" : "Sua mensagem *";
    const taTxt = document.createElement("textarea");
    taTxt.id = "priv-texto";
    taTxt.className = "fb-textarea";
    taTxt.maxLength = 1000;
    const placeholders = {
      avaliacao: "Conte sua experiência com o Otimizador VencerDigital...",
      sugestao: "Descreva a melhoria ou recurso que ajudaria no seu dia a dia...",
      problema: "Conte o que aconteceu, em qual tela e se apareceu alguma mensagem...",
      reclamacao: "Explique o que não funcionou como esperado para podermos corrigir...",
      elogio: "Conte o que você mais gostou no Otimizador VencerDigital...",
    };
    taTxt.placeholder = placeholders[tipo] || "";
    const contLinha = document.createElement("div");
    contLinha.className = "fb-contador-linha";
    const dica = document.createElement("span");
    dica.textContent = "Só a equipe da VencerDigital lê esta mensagem.";
    const contEl = document.createElement("span");
    contEl.textContent = "0 / 1.000";
    contLinha.append(dica, contEl);
    const errTxt = document.createElement("p");
    errTxt.className = "fb-erro-campo";
    errTxt.hidden = true;
    taTxt.addEventListener("input", () => {
      contEl.textContent = `${taTxt.value.length} / 1.000`;
      errTxt.hidden = true;
    });
    cTxt.append(lTxt, taTxt, contLinha, errTxt);

    // Quero uma resposta + contato opcional
    const lblResp = document.createElement("label");
    lblResp.className = "fb-check";
    const cbResp = document.createElement("input");
    cbResp.type = "checkbox";
    cbResp.id = "priv-quer-resposta";
    const spResp = document.createElement("span");
    spResp.textContent = "Quero uma resposta da equipe";
    lblResp.append(cbResp, spResp);

    const cContato = document.createElement("div");
    cContato.className = "fb-campo";
    cContato.hidden = true;
    const lCont = document.createElement("label");
    lCont.htmlFor = "priv-contato";
    lCont.textContent = "Como prefere receber retorno? *";
    const inCont = document.createElement("input");
    inCont.id = "priv-contato";
    inCont.type = "text";
    inCont.className = "fb-input";
    inCont.maxLength = 120;
    inCont.placeholder = "E-mail, WhatsApp ou usuário do Discord";
    const ajCont = document.createElement("span");
    ajCont.className = "fb-ajuda";
    ajCont.textContent = "De 5 a 120 caracteres. Guardado de forma cifrada e usado apenas para responder a este envio.";
    const errCont = document.createElement("p");
    errCont.className = "fb-erro-campo";
    errCont.hidden = true;
    cContato.append(lCont, inCont, ajCont, errCont);

    cbResp.addEventListener("change", () => {
      cContato.hidden = !cbResp.checked;
      errCont.hidden = true;
      if (cbResp.checked) inCont.focus();
    });
    inCont.addEventListener("input", () => { errCont.hidden = true; });

    const acoes = document.createElement("div");
    acoes.className = "fb-estado-acoes";
    const btnEnviar = document.createElement("button");
    btnEnviar.type = "submit";
    btnEnviar.className = "fb-btn fb-btn-primario";
    btnEnviar.textContent = "Enviar para a equipe";
    acoes.append(btnEnviar);

    form.append(cNota, cTxt, lblResp, cContato, acoes);

    // Mantém credencial gerada apenas em memória para reenvio idempotente desta submissão
    let credSubmissao = null;

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      errNota.hidden = errTxt.hidden = errCont.hidden = alertaGeral.hidden = true;
      const nota = seletor.getValor();
      const texto = taTxt.value.trim();
      const querResp = cbResp.checked;
      const contato = inCont.value.trim();
      let invalido = false;
      if (notaObrig && !nota) { errNota.textContent = "Escolha uma nota de 1 a 5 estrelas."; errNota.hidden = false; invalido = true; }
      if (!notaObrig && !texto) { errTxt.textContent = "Escreva sua mensagem antes de enviar."; errTxt.hidden = false; invalido = true; }
      if (texto.length > 1000) { errTxt.textContent = "Máximo de 1.000 caracteres."; errTxt.hidden = false; invalido = true; }
      if (querResp && (contato.length < 5 || contato.length > 120)) {
        errCont.textContent = "Informe um contato entre 5 e 120 caracteres.";
        errCont.hidden = false;
        invalido = true;
      }
      if (invalido) return;

      btnEnviar.disabled = true;
      try {
        if (!credSubmissao) credSubmissao = F.gerarCredencialEComprovante();
        await F.api.postFeedbackPrivado({
          tipo,
          nota,
          texto,
          quer_resposta: querResp,
          contato: querResp ? contato : null,
          credencial: credSubmissao.credencial,
          _hp: hpInput.value,
        }, estado.idemFeedback);

        const comprovanteGerado = credSubmissao.comprovante;
        credSubmissao = null;
        estado.idemFeedback = F.gerarIdempotencyKey();

        // Exibe comprovante UMA VEZ em memória (nunca salvo em storage/cookie/URL)
        painelCorpo.textContent = "";
        const box = document.createElement("div");
        box.className = "fb-comprovante-box";
        box.setAttribute("role", "status");

        const h3 = document.createElement("h3");
        h3.style.margin = "0";
        h3.textContent = "Recebido! Guarde este código para acompanhar:";

        const codWrap = document.createElement("div");
        codWrap.className = "fb-comprovante-codigo";
        const codeEl = document.createElement("code");
        codeEl.id = "comprovante-gerado";
        codeEl.textContent = comprovanteGerado;
        const btnCopiar = document.createElement("button");
        btnCopiar.type = "button";
        btnCopiar.className = "fb-btn fb-btn-primario";
        btnCopiar.textContent = "Copiar";
        btnCopiar.addEventListener("click", async () => {
          try {
            await navigator.clipboard.writeText(comprovanteGerado);
            btnCopiar.textContent = "Copiado";
            F.avisarToast("Código copiado para a área de transferência.");
          } catch {
            F.avisarToast("Selecione e copie o código exibido acima.");
          }
        });
        codWrap.append(codeEl, btnCopiar);

        const avisoMem = document.createElement("p");
        avisoMem.className = "fb-alerta fb-alerta-aviso";
        avisoMem.style.margin = "0";
        avisoMem.textContent = "Este código não fica salvo neste navegador. Sem ele, não dá para acompanhar.";

        const acFim = document.createElement("div");
        acFim.className = "fb-estado-acoes";
        acFim.style.marginTop = "4px";
        const linkAcomp = document.createElement(F.MODO_EXEMPLO ? "button" : "a");
        linkAcomp.className = "fb-btn fb-btn-secundario";
        if (!F.MODO_EXEMPLO) linkAcomp.href = F.linkComExemplo("/acompanhar/");
        linkAcomp.textContent = "Ir para Acompanhar envio";
        let consultaLocal = null;
        // A demonstração não tem servidor. Consultar o mesmo registro nesta página
        // evita perder o mapa em memória ou persistir a credencial no navegador.
        if (F.MODO_EXEMPLO) {
          avisoMem.textContent = "Demonstração local. Este envio existe apenas nesta página e desaparece ao sair ou atualizar.";
          linkAcomp.type = "button";
          linkAcomp.textContent = "Acompanhar este envio";
          const consulta = document.createElement("div");
          consulta.id = "consulta-local";
          consulta.tabIndex = -1;
          consulta.setAttribute("role", "status");
          consulta.hidden = true;
          linkAcomp.addEventListener("click", async (evento) => {
            evento.preventDefault();
            consulta.hidden = false;
            consulta.textContent = "Consultando…";
            try {
              const dados = await F.api.postConsultarAcompanhamento([comprovanteGerado]);
              const envio = dados.itens?.[0]?.feedback;
              if (!envio) {
                consulta.textContent = "Envio não encontrado nesta demonstração.";
              } else {
                const titulo = document.createElement("strong");
                titulo.textContent = F.ROTULOS_TIPO[envio.tipo] + " · " +
                  (envio.estado_atendimento === "recebido" ? "Recebido" : envio.estado_atendimento);
                const mensagem = document.createElement("p");
                mensagem.textContent = envio.texto || "Sem comentário";
                consulta.replaceChildren(titulo, mensagem);
              }
            } catch (erro) {
              consulta.textContent = F.textoErroAmigavel(erro);
            }
            consulta.focus({ preventScroll: true });
            consulta.scrollIntoView({ block: "nearest" });
          });
          consultaLocal = consulta;
        }
        const btnNovo = document.createElement("button");
        btnNovo.type = "button";
        btnNovo.className = "fb-btn fb-btn-sutil";
        btnNovo.textContent = "Enviar outra mensagem";
        btnNovo.addEventListener("click", () => renderizarPainelEnvio());
        acFim.append(linkAcomp, btnNovo);

        box.append(h3, codWrap, avisoMem, acFim);
        if (consultaLocal) box.append(consultaLocal);
        painelCorpo.append(box);
      } catch (err) {
        btnEnviar.disabled = false;
        if (err.campo === "nota") { errNota.textContent = F.textoErroAmigavel(err); errNota.hidden = false; }
        else if (err.campo === "texto") { errTxt.textContent = F.textoErroAmigavel(err); errTxt.hidden = false; }
        else if (err.campo === "contato") { errCont.textContent = F.textoErroAmigavel(err); errCont.hidden = false; }
        else {
          alertaGeral.hidden = false;
          alertaGeral.className = "fb-alerta fb-alerta-erro";
          alertaGeral.textContent = F.textoErroAmigavel(err);
        }
      }
    });

    frag.append(form);
    return frag;
  }

  function renderizarPainelEnvio() {
    botoesTipo.forEach((b) => b.setAttribute("aria-selected", String(b.dataset.tipo === estado.tipoAtual)));
    painelCorpo.textContent = "";

    if (estado.tipoAtual === "avaliacao") {
      const modoBar = document.createElement("div");
      modoBar.className = "fb-modo-aval";
      modoBar.setAttribute("role", "group");
      modoBar.setAttribute("aria-label", "Visibilidade da avaliação");

      const bPub = document.createElement("button");
      bPub.type = "button";
      bPub.setAttribute("aria-pressed", String(estado.modoAvaliacao === "publica"));
      bPub.textContent = "Publicar no site (com conta Google)";
      bPub.addEventListener("click", () => { estado.modoAvaliacao = "publica"; renderizarPainelEnvio(); });

      const bPriv = document.createElement("button");
      bPriv.type = "button";
      bPriv.setAttribute("aria-pressed", String(estado.modoAvaliacao === "privada"));
      bPriv.textContent = "Avaliação privada (sem login)";
      bPriv.addEventListener("click", () => { estado.modoAvaliacao = "privada"; renderizarPainelEnvio(); });

      modoBar.append(bPub, bPriv);
      painelCorpo.append(modoBar);
      painelCorpo.append(estado.modoAvaliacao === "publica" ? renderizarAvaliacaoPublica() : renderizarFeedbackPrivado("avaliacao"));
    } else {
      painelCorpo.append(renderizarFeedbackPrivado(estado.tipoAtual));
    }
  }

  botoesTipo.forEach((btn) => {
    btn.addEventListener("click", () => {
      estado.tipoAtual = btn.dataset.tipo;
      renderizarPainelEnvio();
    });
  });

  async function carregarSessaoEConta() {
    try {
      const [prov, sess] = await Promise.all([
        F.api.getProvedores().catch(() => ({ provedores: [] })),
        F.api.getSessao().catch(() => ({ logado: false, usuario: null, csrf: "", tem_avaliacao: false })),
      ]);
      estado.provedores = Array.isArray(prov?.provedores) ? prov.provedores : [];
      estado.sessao = sess;
      if (sess?.logado && sess.tem_avaliacao) {
        estado.minhaAvaliacao = await F.api.getMinhaAvaliacao().catch(() => null);
      } else {
        estado.minhaAvaliacao = null;
      }
    } catch {
      estado.provedores = [];
      estado.sessao = { logado: false, usuario: null, csrf: "", tem_avaliacao: false };
      estado.minhaAvaliacao = null;
    }
  }

  async function iniciar() {
    const destino = location.hash;
    const irAoFormulario = destino === "#avaliar" || destino === "#enviar-feedback";
    let interagiu = false;
    const avisar = () => { interagiu = true; };
    const eventos = ["wheel", "pointerdown", "touchstart", "keydown"];
    if (irAoFormulario) {
      for (const tipo of eventos) window.addEventListener(tipo, avisar, { passive: true });
    }
    atualizarChipsFiltro();
    await Promise.all([carregarPublico(), carregarSessaoEConta()]);
    renderizarPainelEnvio();
    if (!irAoFormulario) return;
    // A lista e as fontes mudam a posição da âncora após o primeiro desenho.
    await document.fonts.ready;
    requestAnimationFrame(() => {
      for (const tipo of eventos) window.removeEventListener(tipo, avisar);
      if (interagiu || location.hash !== destino) return;
      document.getElementById("avaliar")?.scrollIntoView({ block: "start", behavior: "instant" });
    });
  }

  iniciar();
})();
