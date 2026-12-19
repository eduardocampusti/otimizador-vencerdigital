/* Otimizador VencerDigital — Página /minha-conta/ (Contrato §4, §5, §6, §10.5 e [F4]) */
(() => {
  "use strict";

  const F = window.OtzFeedback;
  if (!F) return;

  F.iniciarEstruturaSubpagina();
  const mainEl = document.getElementById("conteudo-conta");
  F.renderizarFaixaDemo(mainEl);

  const alertaEl = document.getElementById("conta-alerta");
  const palcoEl = document.getElementById("conta-palco");

  const st = {
    provedores: [],
    regras: F.REGRAS_PADRAO,
    sessao: null,
    conta: null,
    minhaAvaliacao: null,
    editandoAval: false,
    feedbacks: null,
    filtroTipo: "",
    paginaFb: 1,
    erroCarga: null,
  };

  function mostrarAlerta(tipo, texto) {
    if (!alertaEl) return;
    if (!texto) { alertaEl.hidden = true; alertaEl.textContent = ""; return; }
    alertaEl.hidden = false;
    alertaEl.className = `fb-alerta fb-alerta-${tipo}`;
    alertaEl.setAttribute("role", tipo === "erro" ? "alert" : "status");
    alertaEl.textContent = texto;
  }

  const retorno = F.lerRetornoLogin();
  if (retorno) {
    mostrarAlerta(retorno.codigo === "cancelado" ? "aviso" : "erro", retorno.mensagem);
  }

  function criarBotaoGoogleConta(texto, reautenticar = false) {
    const a = document.createElement("a");
    a.className = "fb-btn fb-btn-google";
    a.href = F.urlEntrarGoogle("/minha-conta/", reautenticar);
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("aria-hidden", "true");
    for (const [fill, d] of [
      ["#EA4335", "M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"],
      ["#4285F4", "M23.49 12.27c0-.79-.07-1.54-.19-2.27H12v4.51h6.47c-.29 1.48-1.14 2.73-2.4 3.58v3h3.86c2.26-2.09 3.56-5.17 3.56-8.82z"],
      ["#FBBC05", "M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"],
      ["#34A853", "M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"],
    ]) {
      const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
      p.setAttribute("fill", fill);
      p.setAttribute("d", d);
      svg.append(p);
    }
    const sp = document.createElement("span");
    sp.textContent = texto;
    a.append(svg, sp);
    if (F.MODO_EXEMPLO && F.demo) {
      a.addEventListener("click", async (e) => {
        e.preventDefault();
        await F.demo.simularLogin(reautenticar);
        mostrarAlerta("sucesso", reautenticar ? "Reautenticação concluída (simulação local)." : "Sessão iniciada com sucesso (simulação local).");
        await carregarTudo();
      });
    }
    return a;
  }

  function renderizarDeslogado() {
    palcoEl.textContent = "";
    const sec = document.createElement("section");
    sec.className = "fb-conta-secao";
    const h2 = document.createElement("h2");
    h2.textContent = "Entre para gerenciar sua avaliação e mensagens";
    const p = document.createElement("p");
    p.style.margin = "0";
    p.style.color = "var(--tinta-suave)";
    const googleOk = st.provedores.includes("google");
    p.textContent = googleOk
      ? "Usamos sua conta Google apenas para identificar uma avaliação por pessoa. Nome, foto e e-mail do Google nunca são guardados ou exibidos."
      : "O login com Google está indisponível neste momento. Se você enviou uma mensagem privada sem login, consulte o andamento em Acompanhar envio.";
    sec.append(h2, p);

    const ac = document.createElement("div");
    ac.className = "fb-estado-acoes";
    ac.style.marginTop = "4px";
    if (googleOk) ac.append(criarBotaoGoogleConta("Entrar com Google"));
    const aAcomp = document.createElement("a");
    aAcomp.className = "fb-btn fb-btn-secundario";
    aAcomp.href = F.linkComExemplo("/acompanhar/");
    aAcomp.textContent = "Acompanhar com código OTZ1";
    ac.append(aAcomp);
    sec.append(ac);
    palcoEl.append(sec);
  }

  function criarSecaoPerfil() {
    const sec = document.createElement("section");
    sec.className = "fb-conta-secao";
    const h2 = document.createElement("h2");
    h2.textContent = "Nome público e conta";
    const meta = document.createElement("p");
    meta.className = "fb-ajuda";
    meta.style.margin = "0";
    meta.textContent = `Conectado via Google · Conta criada em ${F.formatarData(st.conta?.criada_em)}` +
      (typeof st.sessao?.autenticada_ha_segundos === "number"
        ? ` · Autenticada há ${Math.max(1, Math.round(st.sessao.autenticada_ha_segundos / 60))} min`
        : "");

    const form = document.createElement("form");
    form.className = "fb-form";
    form.noValidate = true;

    const cNome = document.createElement("div");
    cNome.className = "fb-campo";
    const lbl = document.createElement("label");
    lbl.htmlFor = "conta-nome-input";
    lbl.textContent = "Nome público exibido nas avaliações";
    const input = document.createElement("input");
    input.id = "conta-nome-input";
    input.type = "text";
    input.className = "fb-input";
    input.maxLength = 40;
    input.placeholder = "Ex.: Marina T.";
    input.value = st.conta?.nome || st.sessao?.usuario?.nome || "";
    const aj = document.createElement("span");
    aj.className = "fb-ajuda";
    aj.textContent = "Mudar o nome público coloca sua avaliação ativa novamente em conferência antes de retornar ao ar.";
    const errEl = document.createElement("p");
    errEl.className = "fb-erro-campo";
    errEl.hidden = true;
    cNome.append(lbl, input, aj, errEl);

    const ac = document.createElement("div");
    ac.className = "fb-estado-acoes";
    ac.style.marginTop = "2px";
    const btnSalvar = document.createElement("button");
    btnSalvar.type = "submit";
    btnSalvar.className = "fb-btn fb-btn-primario";
    btnSalvar.textContent = "Salvar nome público";

    const btnSair = document.createElement("button");
    btnSair.type = "button";
    btnSair.className = "fb-btn fb-btn-secundario";
    btnSair.textContent = "Sair";
    btnSair.addEventListener("click", async () => {
      btnSair.disabled = true;
      try {
        await F.api.postSair();
        mostrarAlerta("info", "Você saiu da sua conta neste navegador.");
        await carregarTudo();
      } catch (err) {
        btnSair.disabled = false;
        mostrarAlerta("erro", F.textoErroAmigavel(err));
      }
    });
    ac.append(btnSalvar, btnSair);

    form.append(cNome, ac);
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      errEl.hidden = true;
      const nome = input.value.trim();
      const eNome = F.validarNomePublico(nome);
      if (eNome) { errEl.textContent = eNome; errEl.hidden = false; return; }
      btnSalvar.disabled = true;
      try {
        await F.api.putContaNome(nome);
        mostrarAlerta("sucesso", "Nome público atualizado. Se houver avaliação ativa, ela volta para conferência da equipe.");
        await carregarTudo();
      } catch (err) {
        btnSalvar.disabled = false;
        errEl.textContent = F.textoErroAmigavel(err);
        errEl.hidden = false;
      }
    });

    sec.append(h2, meta, form);
    return sec;
  }

  function criarSecaoMinhaAvaliacao() {
    const sec = document.createElement("section");
    sec.className = "fb-conta-secao";
    const h2 = document.createElement("h2");
    h2.textContent = "Sua avaliação ativa";
    sec.append(h2);

    if (!st.minhaAvaliacao) {
      const p = document.createElement("p");
      p.style.margin = "0";
      p.style.color = "var(--tinta-suave)";
      p.textContent = "Você não possui avaliação pública ativa no momento.";
      const a = document.createElement("a");
      a.className = "fb-btn fb-btn-primario";
      a.style.justifySelf = "start";
      a.href = F.linkComExemplo("/avaliacoes/#avaliar");
      a.textContent = "Avaliar o Otimizador";
      sec.append(p, a);
      return sec;
    }

    const m = st.minhaAvaliacao;
    if (!st.editandoAval) {
      const topo = document.createElement("div");
      topo.className = "fb-card-topo";
      topo.append(F.criarEstrelasLeitura(m.nota, { tamanho: 20 }));
      const dt = document.createElement("span");
      dt.className = "fb-ajuda";
      dt.textContent = `Atualizada em ${F.formatarData(m.atualizado_em, true)}`;
      topo.append(dt);

      const estadoBox = document.createElement("div");
      estadoBox.className = "fb-alerta fb-alerta-info";
      estadoBox.style.margin = "0";
      estadoBox.textContent = F.textoEstadoPublicacao(m, st.regras?.motivos);

      sec.append(topo, estadoBox);

      if (m.texto) {
        const txt = document.createElement("p");
        txt.className = "fb-comentario";
        txt.style.margin = "0";
        txt.textContent = m.texto;
        sec.append(txt);
      }

      const erroAcao = document.createElement("div");
      erroAcao.hidden = true;
      sec.append(erroAcao);

      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      ac.style.marginTop = "2px";

      const btnEd = document.createElement("button");
      btnEd.type = "button";
      btnEd.className = "fb-btn fb-btn-secundario";
      btnEd.textContent = "Editar avaliação";
      btnEd.addEventListener("click", () => { st.editandoAval = true; renderizarLogado(); });

      const btnRet = document.createElement("button");
      btnRet.type = "button";
      btnRet.className = "fb-btn fb-btn-perigo";
      btnRet.textContent = "Tirar do ar";
      btnRet.addEventListener("click", async () => {
        btnRet.disabled = true;
        erroAcao.hidden = true;
        try {
          await F.api.deleteMinhaAvaliacao();
          mostrarAlerta("sucesso", "Sua avaliação foi retirada do ar e a autorização de publicação foi revogada.");
          await carregarTudo();
        } catch (err) {
          btnRet.disabled = false;
          erroAcao.hidden = false;
          erroAcao.className = "fb-alerta fb-alerta-erro";
          erroAcao.textContent = F.textoErroAmigavel(err);
          if (err.codigo === "reautenticar" && st.provedores.includes("google")) {
            const w = document.createElement("div");
            w.style.marginTop = "10px";
            w.append(criarBotaoGoogleConta("Entrar novamente com Google", true));
            erroAcao.append(w);
          }
        }
      });

      ac.append(btnEd, btnRet);
      sec.append(ac);
      return sec;
    }

    // Edição inline da avaliação ativa
    const form = document.createElement("form");
    form.className = "fb-form";
    form.noValidate = true;

    const cNota = document.createElement("div");
    cNota.className = "fb-campo";
    const stBox = document.createElement("div");
    const seletor = F.montarSeletorEstrelas(stBox, { valorInicial: m.nota, opcional: false });
    cNota.append(stBox);

    const cTxt = document.createElement("div");
    cTxt.className = "fb-campo";
    const lTxt = document.createElement("label");
    lTxt.htmlFor = "conta-aval-txt";
    lTxt.textContent = "Comentário (até 1.000 caracteres)";
    const ta = document.createElement("textarea");
    ta.id = "conta-aval-txt";
    ta.className = "fb-textarea";
    ta.maxLength = 1000;
    ta.value = m.texto || "";
    const errEl = document.createElement("p");
    errEl.className = "fb-erro-campo";
    errEl.hidden = true;
    cTxt.append(lTxt, ta, errEl);

    const ac = document.createElement("div");
    ac.className = "fb-estado-acoes";
    ac.style.marginTop = "2px";
    const bSave = document.createElement("button");
    bSave.type = "submit";
    bSave.className = "fb-btn fb-btn-primario";
    bSave.textContent = "Salvar alterações";
    const bCanc = document.createElement("button");
    bCanc.type = "button";
    bCanc.className = "fb-btn fb-btn-secundario";
    bCanc.textContent = "Cancelar";
    bCanc.addEventListener("click", () => { st.editandoAval = false; renderizarLogado(); });
    ac.append(bSave, bCanc);

    form.append(cNota, cTxt, ac);
    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      errEl.hidden = true;
      const nota = seletor.getValor();
      const nome = st.conta?.nome || st.sessao?.usuario?.nome || "";
      if (!nota) { errEl.textContent = "Selecione uma nota de 1 a 5 estrelas."; errEl.hidden = false; return; }
      bSave.disabled = true;
      try {
        await F.api.putMinhaAvaliacao({ nota, texto: ta.value.trim(), nome });
        st.editandoAval = false;
        mostrarAlerta("sucesso", "Avaliação editada. Ela passa novamente pela conferência da equipe antes de retornar ao ar.");
        await carregarTudo();
      } catch (err) {
        bSave.disabled = false;
        errEl.textContent = F.textoErroAmigavel(err);
        errEl.hidden = false;
      }
    });

    sec.append(form);
    return sec;
  }

  function criarSecaoMensagens() {
    const sec = document.createElement("section");
    sec.className = "fb-conta-secao";
    const h2 = document.createElement("h2");
    h2.textContent = "Minhas mensagens";
    sec.append(h2);

    const chips = document.createElement("div");
    chips.className = "fb-chips";
    const tipos = [["", "Todas"], ["avaliacao", "Avaliação"], ["sugestao", "Sugestão"], ["problema", "Problema"], ["reclamacao", "Reclamação"], ["elogio", "Elogio"]];
    for (const [val, rot] of tipos) {
      const b = document.createElement("button");
      b.type = "button";
      b.className = "fb-chip" + (st.filtroTipo === val ? " ativo" : "");
      b.textContent = rot;
      b.addEventListener("click", async () => {
        st.filtroTipo = val;
        st.paginaFb = 1;
        await carregarFeedbacks();
        renderizarLogado();
      });
      chips.append(b);
    }
    sec.append(chips);

    const itens = st.feedbacks?.itens || [];
    if (!itens.length) {
      const p = document.createElement("p");
      p.className = "fb-ajuda";
      p.style.margin = "0";
      p.textContent = "Nenhuma mensagem vinculada à sua conta com este filtro.";
      sec.append(p);
      return sec;
    }

    const lista = document.createElement("div");
    lista.className = "fb-lista";
    for (const fb of itens) {
      const art = document.createElement("article");
      art.className = "fb-card";
      art.style.boxShadow = "none";

      const topo = document.createElement("div");
      topo.className = "fb-card-topo";
      const badges = document.createElement("div");
      badges.className = "fb-badges";
      const bt = document.createElement("span");
      bt.className = "fb-badge";
      bt.textContent = F.ROTULOS_TIPO[fb.tipo] || fb.tipo;
      const atd = F.infoAtendimento(fb);
      const ba = document.createElement("span");
      ba.className = "fb-badge " + (fb.estado_atendimento === "implementado" || fb.estado_atendimento === "resolvido" ? "fb-badge-verde" : "fb-badge-amber");
      ba.textContent = atd.etiqueta;
      badges.append(bt, ba);
      topo.append(badges);
      if (fb.nota) topo.append(F.criarEstrelasLeitura(fb.nota, { tamanho: 16 }));
      art.append(topo);

      const meta = document.createElement("div");
      meta.className = "fb-meta-data";
      meta.textContent = `${F.formatarData(fb.criado_em)} · ${F.textoEstadoPublicacao(fb, st.regras?.motivos)}`;
      art.append(meta);

      if (atd.destaque) {
        const dest = document.createElement("div");
        dest.className = "fb-alerta fb-alerta-sucesso";
        dest.style.margin = "12px 0 0";
        dest.textContent = atd.destaque;
        art.append(dest);
      }

      if (fb.texto) {
        const p = document.createElement("p");
        p.className = "fb-comentario";
        p.textContent = fb.texto;
        art.append(p);
      }

      if (Array.isArray(fb.respostas) && fb.respostas.length) {
        for (const r of fb.respostas) {
          const resp = document.createElement("div");
          resp.className = "fb-resposta";
          const rt = document.createElement("div");
          rt.className = "fb-resposta-topo";
          const sl = document.createElement("span");
          sl.className = "fb-resposta-selo";
          sl.textContent = r.publica ? "Resposta pública da VencerDigital" : "Resposta da equipe VencerDigital";
          const rd = document.createElement("span");
          rd.className = "fb-resposta-data";
          rd.textContent = F.formatarData(r.editada_em || r.criada_em);
          rt.append(sl, rd);
          const rx = document.createElement("p");
          rx.className = "fb-resposta-texto";
          rx.textContent = r.texto;
          resp.append(rt, rx);
          art.append(resp);
        }
      }
      lista.append(art);
    }
    sec.append(lista);

    if (st.feedbacks?.paginas > 1) {
      const pag = document.createElement("div");
      pag.className = "fb-paginacao";
      const inf = document.createElement("span");
      inf.className = "fb-paginacao-info";
      inf.textContent = `Página ${st.feedbacks.pagina} de ${st.feedbacks.paginas}`;
      const btns = document.createElement("div");
      btns.className = "fb-paginacao-botoes";
      const ant = document.createElement("button");
      ant.type = "button";
      ant.className = "fb-btn fb-btn-secundario";
      ant.textContent = "Anterior";
      ant.disabled = st.paginaFb <= 1;
      ant.addEventListener("click", async () => { st.paginaFb -= 1; await carregarFeedbacks(); renderizarLogado(); });
      const prox = document.createElement("button");
      prox.type = "button";
      prox.className = "fb-btn fb-btn-secundario";
      prox.textContent = "Próxima";
      prox.disabled = st.paginaFb >= st.feedbacks.paginas;
      prox.addEventListener("click", async () => { st.paginaFb += 1; await carregarFeedbacks(); renderizarLogado(); });
      btns.append(ant, prox);
      pag.append(inf, btns);
      sec.append(pag);
    }

    return sec;
  }

  function criarSecaoExclusao() {
    const sec = document.createElement("section");
    sec.className = "fb-conta-secao";
    sec.style.borderColor = "rgba(185, 28, 28, .20)";

    const h2 = document.createElement("h2");
    h2.textContent = "Apagar minha conta";
    const p = document.createElement("p");
    p.style.margin = "0";
    p.style.color = "var(--tinta-suave)";
    p.textContent = "Apagar a conta remove seu nome público, encerra todas as sessões, retira sua avaliação do ar e revoga autorizações. Por segurança, esta ação exige que você tenha entrado nos últimos 10 minutos — pode ser necessário entrar novamente com o Google.";

    const lblMsg = document.createElement("label");
    lblMsg.className = "fb-check";
    const cbMsg = document.createElement("input");
    cbMsg.type = "checkbox";
    cbMsg.id = "apagar-mensagens";
    cbMsg.checked = true;
    const spMsg = document.createElement("span");
    spMsg.textContent = "Apagar também minhas mensagens privadas vinculadas a esta conta.";
    lblMsg.append(cbMsg, spMsg);

    const erroDel = document.createElement("div");
    erroDel.hidden = true;

    const btnAbrir = document.createElement("button");
    btnAbrir.type = "button";
    btnAbrir.className = "fb-btn fb-btn-perigo";
    btnAbrir.style.justifySelf = "start";
    btnAbrir.textContent = "Apagar minha conta";

    const confBox = document.createElement("div");
    confBox.hidden = true;
    confBox.className = "fb-alerta fb-alerta-erro";
    confBox.style.margin = "0";
    const pConf = document.createElement("p");
    pConf.style.margin = "0 0 12px";
    pConf.textContent = "Esta ação não pode ser desfeita. Deseja realmente apagar sua conta agora?";
    const rowC = document.createElement("div");
    rowC.className = "fb-estado-acoes";
    rowC.style.marginTop = "0";
    const btnSim = document.createElement("button");
    btnSim.type = "button";
    btnSim.className = "fb-btn fb-btn-perigo";
    btnSim.textContent = "Confirmar exclusão da conta";
    const btnNao = document.createElement("button");
    btnNao.type = "button";
    btnNao.className = "fb-btn fb-btn-secundario";
    btnNao.textContent = "Cancelar";
    rowC.append(btnSim, btnNao);
    confBox.append(pConf, rowC);

    btnAbrir.addEventListener("click", () => { btnAbrir.hidden = true; confBox.hidden = false; });
    btnNao.addEventListener("click", () => { confBox.hidden = true; btnAbrir.hidden = false; erroDel.hidden = true; });

    btnSim.addEventListener("click", async () => {
      btnSim.disabled = true;
      erroDel.hidden = true;
      try {
        await F.api.deleteConta(cbMsg.checked);
        mostrarAlerta("sucesso", "Sua conta foi apagada e sua avaliação foi retirada do ar.");
        await carregarTudo();
      } catch (err) {
        btnSim.disabled = false;
        erroDel.hidden = false;
        erroDel.className = "fb-alerta fb-alerta-erro";
        erroDel.textContent = F.textoErroAmigavel(err);
        if (err.codigo === "reautenticar" && st.provedores.includes("google")) {
          const w = document.createElement("div");
          w.style.marginTop = "10px";
          w.append(criarBotaoGoogleConta("Entrar novamente com Google para confirmar", true));
          erroDel.append(w);
        }
      }
    });

    sec.append(h2, p, lblMsg, erroDel, btnAbrir, confBox);
    return sec;
  }

  function renderizarLogado() {
    palcoEl.textContent = "";
    palcoEl.append(
      criarSecaoPerfil(),
      criarSecaoMinhaAvaliacao(),
      criarSecaoMensagens(),
      criarSecaoExclusao()
    );
  }

  async function carregarFeedbacks() {
    if (!st.sessao?.logado) { st.feedbacks = null; return; }
    st.feedbacks = await F.api.getMeusFeedbacks({
      pagina: st.paginaFb,
      por_pagina: 10,
      tipo: st.filtroTipo || undefined,
    }).catch(() => ({ itens: [], pagina: 1, paginas: 0, total: 0 }));
  }

  async function carregarTudo() {
    try {
      const [prov, regras, sess] = await Promise.all([
        F.api.getProvedores().catch(() => ({ provedores: [] })),
        F.api.getRegras().catch(() => F.REGRAS_PADRAO),
        F.api.getSessao(),
      ]);
      st.provedores = Array.isArray(prov?.provedores) ? prov.provedores : [];
      st.regras = regras;
      st.sessao = sess;
      if (!sess?.logado) {
        st.conta = null;
        st.minhaAvaliacao = null;
        st.feedbacks = null;
        renderizarDeslogado();
        return;
      }
      const [conta, minha] = await Promise.all([
        F.api.getConta(),
        sess.tem_avaliacao ? F.api.getMinhaAvaliacao().catch(() => null) : Promise.resolve(null),
      ]);
      st.conta = conta;
      st.minhaAvaliacao = minha;
      await carregarFeedbacks();
      renderizarLogado();
    } catch (err) {
      palcoEl.textContent = "";
      const box = document.createElement("div");
      box.className = "fb-estado-box";
      box.setAttribute("role", "alert");
      const h = document.createElement("h3");
      h.textContent = "Não foi possível carregar sua conta agora";
      const p = document.createElement("p");
      p.textContent = F.textoErroAmigavel(err);
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      const b = document.createElement("button");
      b.type = "button";
      b.className = "fb-btn fb-btn-primario";
      b.textContent = "Tentar de novo";
      b.addEventListener("click", carregarTudo);
      ac.append(b);
      box.append(h, p, ac);
      palcoEl.append(box);
    }
  }

  carregarTudo();
})();
