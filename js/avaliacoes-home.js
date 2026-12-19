/* Otimizador VencerDigital — Seção de avaliações na página inicial (#avaliacoes) */
(() => {
  "use strict";

  const F = window.OtzFeedback;
  const sec = document.getElementById("avaliacoes");
  if (!F || !sec) return;

  const miolo = sec.querySelector(".avaliacoes-home-miolo");
  const palco = document.getElementById("avaliacoes-home-palco");
  if (!miolo || !palco) return;

  F.sincronizarLinksExemplo();
  F.renderizarFaixaDemo(miolo);

  const reduzido = matchMedia("(prefers-reduced-motion: reduce)").matches;
  let barrasVisiveis = reduzido;
  let distElAtual = null;

  if (!reduzido && "IntersectionObserver" in window) {
    const obs = new IntersectionObserver((entradas) => {
      if (entradas.some((e) => e.isIntersecting)) {
        barrasVisiveis = true;
        distElAtual?.classList.add("animado");
        palco.querySelectorAll(".fb-card.fb-entrar").forEach((c, idx) => {
          setTimeout(() => c.classList.add("visivel"), idx * 80);
        });
        obs.disconnect();
      }
    }, { threshold: 0.14 });
    obs.observe(sec);
  }

  function renderizarEsqueleto() {
    palco.textContent = "";
    const grade = document.createElement("div");
    grade.className = "fb-grade-home";
    grade.setAttribute("aria-busy", "true");
    grade.setAttribute("aria-label", "Carregando avaliações");

    const esq = document.createElement("div");
    esq.className = "fb-resumo-card";
    for (const [w, h, mt] of [["42%", 52, 0], ["68%", 18, 14], ["100%", 10, 24], ["100%", 10, 12], ["100%", 10, 12], ["100%", 10, 12], ["100%", 10, 12]]) {
      const b = document.createElement("div");
      b.className = "fb-esqueleto";
      b.style.cssText = `width:${w};height:${h}px;margin-top:${mt}px`;
      esq.append(b);
    }

    const dir = document.createElement("div");
    dir.className = "fb-lista";
    for (let i = 0; i < 3; i++) {
      const c = document.createElement("div");
      c.className = "fb-card";
      for (const [w, h, mt] of [["46%", 18, 0], ["92%", 14, 14], ["76%", 14, 8]]) {
        const b = document.createElement("div");
        b.className = "fb-esqueleto";
        b.style.cssText = `width:${w};height:${h}px;margin-top:${mt}px`;
        c.append(b);
      }
      dir.append(c);
    }
    grade.append(esq, dir);
    palco.append(grade);
  }

  function criarCartaoAvaliacao(item, motivos, idx) {
    const art = document.createElement("article");
    art.className = "fb-card" + (!barrasVisiveis ? " fb-entrar" : "");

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

    topo.append(autorBloco, F.criarEstrelasLeitura(item.nota, { tamanho: 17 }));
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
    art.append(meta);

    if (item.texto_removido) {
      const p = document.createElement("p");
      p.className = "fb-comentario-removido";
      const mot = F.buscarMotivo(item.texto_removido, motivos);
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

    if (barrasVisiveis && art.classList.contains("fb-entrar")) {
      setTimeout(() => art.classList.add("visivel"), idx * 60);
    }
    return art;
  }

  function renderizarVazio() {
    palco.textContent = "";
    const box = document.createElement("div");
    box.className = "fb-estado-box";
    const h3 = document.createElement("h3");
    h3.textContent = "Ainda não há avaliações publicadas";
    const p = document.createElement("p");
    p.textContent = "Seja a primeira pessoa a avaliar. Conte como o Otimizador VencerDigital funcionou no seu computador ou envie uma sugestão para a equipe.";
    box.append(h3, p);
    palco.append(box);
  }

  function renderizarErro(err) {
    palco.textContent = "";
    const box = document.createElement("div");
    box.className = "fb-estado-box";
    box.setAttribute("role", "status");
    const h3 = document.createElement("h3");
    h3.textContent = "Não deu para carregar as avaliações agora";
    const p = document.createElement("p");
    p.textContent = err?.retryAfter
      ? `O serviço de avaliações está temporariamente indisponível. Tente novamente em cerca de ${err.retryAfter} segundos.`
      : "Não foi possível consultar as avaliações publicadas neste momento. Você ainda pode abrir a página completa ou tentar novamente.";
    const ac = document.createElement("div");
    ac.className = "fb-estado-acoes";
    const retry = document.createElement("button");
    retry.type = "button";
    retry.className = "fb-btn fb-btn-primario";
    retry.textContent = "Tentar de novo";
    retry.addEventListener("click", carregar);
    ac.append(retry);
    box.append(h3, p, ac);
    palco.append(box);
  }

  function renderizarConteudo(resumo, lista, regras) {
    palco.textContent = "";
    if (!resumo || resumo.total === 0) {
      renderizarVazio();
      return;
    }

    const grade = document.createElement("div");
    grade.className = "fb-grade-home";

    const cardResumo = document.createElement("div");
    cardResumo.className = "fb-resumo-card";

    if (resumo.poucas || resumo.total < 5) {
      const t = document.createElement("h3");
      t.className = "fb-poucas-titulo";
      t.textContent = `${resumo.total} ${resumo.total === 1 ? "avaliação" : "avaliações"} até agora`;
      const p = document.createElement("p");
      p.className = "fb-poucas-aviso";
      p.textContent = "As primeiras avaliações já estão no ar. Para manter transparência estatística, a média geral só é destacada a partir de 5 avaliações publicadas.";
      cardResumo.append(t, p);
    } else {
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
      det.append(F.criarEstrelasLeitura(resumo.media, { tamanho: 22, grande: true }), tot);
      topo.append(num, det);
      cardResumo.append(topo);

      const dist = document.createElement("div");
      dist.className = "fb-dist" + (barrasVisiveis ? " animado" : "");
      distElAtual = dist;
      for (let n = 5; n >= 1; n--) {
        const qtd = Number(resumo.distribuicao?.[String(n)] || 0);
        const pct = resumo.total > 0 ? Math.round((qtd / resumo.total) * 100) : 0;
        const linha = document.createElement("div");
        linha.className = "fb-dist-linha";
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

        linha.setAttribute("aria-label", `${n} ${n === 1 ? "estrela" : "estrelas"}: ${qtd} ${qtd === 1 ? "avaliação" : "avaliações"} (${pct}%)`);
        linha.append(rot, trilha, qEl);
        dist.append(linha);
      }
      cardResumo.append(dist);
    }

    const listaEl = document.createElement("div");
    listaEl.className = "fb-lista";
    const motivos = regras?.motivos || F.REGRAS_PADRAO.motivos;
    (lista?.itens || []).slice(0, 3).forEach((item, idx) => {
      listaEl.append(criarCartaoAvaliacao(item, motivos, idx));
    });

    grade.append(cardResumo, listaEl);
    palco.append(grade);

    if (barrasVisiveis) {
      requestAnimationFrame(() => distElAtual?.classList.add("animado"));
    }
  }

  async function carregar() {
    renderizarEsqueleto();
    try {
      const [resumo, lista, regras] = await Promise.all([
        F.api.getResumo(),
        F.api.getAvaliacoes({ pagina: 1, por_pagina: 3, ordem: "recentes" }),
        F.api.getRegras().catch(() => F.REGRAS_PADRAO),
      ]);
      renderizarConteudo(resumo, lista, regras);
    } catch (err) {
      renderizarErro(err);
    }
  }

  carregar();
})();
