/* Otimizador VencerDigital — Ponte App -> Site (/avaliacoes/confirmar/, Contrato §10.4 + [F4]) */
(() => {
  "use strict";

  const F = window.OtzFeedback;
  if (!F) return;

  F.iniciarEstruturaSubpagina();
  const mainEl = document.getElementById("conteudo-confirmar");
  F.renderizarFaixaDemo(mainEl);

  const alertaEl = document.getElementById("confirmar-alerta");
  const palcoEl = document.getElementById("confirmar-palco");
  const simEl = document.getElementById("confirmar-simulador");

  let provedores = [];
  let sessao = null;
  let rascunho = null;
  let pollTimer = null;

  function mostrarAlerta(tipo, texto) {
    if (!alertaEl) return;
    if (!texto) { alertaEl.hidden = true; alertaEl.textContent = ""; return; }
    alertaEl.hidden = false;
    alertaEl.className = `fb-alerta fb-alerta-${tipo}`;
    alertaEl.setAttribute("role", tipo === "erro" ? "alert" : "status");
    alertaEl.textContent = texto;
  }

  function pararPoll() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
  }

  function iniciarPoll() {
    pararPoll();
    pollTimer = setInterval(async () => {
      if (document.visibilityState !== "visible") return;
      if (!rascunho || !["pareamento_pendente", "autorizado_no_site"].includes(rascunho.estado)) {
        pararPoll();
        return;
      }
      try {
        const atual = await F.api.getRascunhoAtual();
        const mudou = atual.estado !== rascunho.estado || atual.versao !== rascunho.versao;
        if (mudou) {
          if (rascunho.estado === "autorizado_no_site" && atual.estado === "aberto") {
            mostrarAlerta("aviso", "A autorização anterior perdeu a validade porque houve uma alteração na conta ou avaliação. Confira novamente e autorize outra vez.");
          }
          rascunho = atual;
          renderizar();
        }
      } catch (err) {
        if (err.status === 404) {
          rascunho = null;
          pararPoll();
          mostrarAlerta("aviso", "O pareamento foi recusado ou encerrado no aplicativo.");
          renderizar();
        } else if (err.status === 410) {
          rascunho = err.dados || { estado: "expirado" };
          pararPoll();
          renderizar();
        }
      }
    }, 3000);
  }

  document.addEventListener("visibilitychange", () => {
    if (document.visibilityState === "visible" && rascunho && ["pareamento_pendente", "autorizado_no_site"].includes(rascunho.estado)) {
      F.api.getRascunhoAtual().then((atual) => {
        if (atual.estado !== rascunho?.estado || atual.versao !== rascunho?.versao) {
          rascunho = atual;
          renderizar();
        }
      }).catch(() => {});
    }
  });

  function criarPassos(etapaAtiva) {
    const nomes = ["1. Parear", "2. Revisar e autorizar", "3. Confirmar no app", "4. Concluído"];
    const bar = document.createElement("div");
    bar.className = "fb-passos";
    bar.setAttribute("aria-label", "Etapas da confirmação");
    nomes.forEach((n, idx) => {
      const s = document.createElement("span");
      s.className = "fb-passo" + (idx + 1 < etapaAtiva ? " feito" : idx + 1 === etapaAtiva ? " ativo" : "");
      s.textContent = n;
      bar.append(s);
    });
    return bar;
  }

  function criarBotaoCancelar(versao) {
    const btn = document.createElement("button");
    btn.type = "button";
    btn.className = "fb-btn fb-btn-perigo";
    btn.textContent = "Cancelar publicação";
    btn.addEventListener("click", async () => {
      btn.disabled = true;
      try {
        rascunho = await F.api.postRascunhoCancelar(versao);
        pararPoll();
        mostrarAlerta(null, "");
        renderizar();
      } catch (err) {
        await tratarErroAcao(err);
        btn.disabled = false;
      }
    });
    return btn;
  }

  function criarBotaoGoogleConfirmar() {
    const a = document.createElement("a");
    a.className = "fb-btn fb-btn-google";
    a.href = F.urlEntrarGoogle("/avaliacoes/confirmar/");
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
    sp.textContent = "Entrar com Google";
    a.append(svg, sp);
    if (F.MODO_EXEMPLO && F.demo) {
      a.addEventListener("click", async (e) => {
        e.preventDefault();
        sessao = await F.demo.simularLogin(false);
        rascunho = await F.api.getRascunhoAtual().catch(() => rascunho);
        F.avisarToast("Login Google simulado (modo demonstração).");
        renderizar();
      });
    }
    return a;
  }

  async function tratarErroAcao(err) {
    if (err.status === 409 && err.codigo === "estado_mudou") {
      mostrarAlerta("aviso", "O estado mudou em outra aba ou no aplicativo (409 estado_mudou). Atualizamos a tela para você conferir novamente.");
      rascunho = err.dados || await F.api.getRascunhoAtual().catch(() => null);
      renderizar();
      return;
    }
    if (err.status === 409 && err.codigo === "rascunho_em_uso") {
      mostrarAlerta("erro", "Este pedido já foi aberto em outro navegador.");
      return;
    }
    if (err.status === 410 || err.codigo === "rascunho_expirado") {
      rascunho = err.dados || { estado: "expirado" };
      pararPoll();
      renderizar();
      return;
    }
    mostrarAlerta("erro", F.textoErroAmigavel(err));
  }

  function renderizar() {
    palcoEl.textContent = "";
    const card = document.createElement("section");
    card.className = "fb-ponte-card";

    // Sem rascunho na sessão -> pedir código exibido no aplicativo
    if (!rascunho) {
      pararPoll();
      card.append(criarPassos(1));
      const h2 = document.createElement("h2");
      h2.style.margin = "0";
      h2.textContent = "Digite o código que aparece no Otimizador";
      const p = document.createElement("p");
      p.style.margin = "0";
      p.textContent = "No aplicativo Windows, marque \"Quero publicar no site\" ao enviar sua avaliação e informe o código curto exibido na janela.";

      const form = document.createElement("form");
      form.className = "fb-form";
      form.noValidate = true;
      const campo = document.createElement("div");
      campo.className = "fb-campo";
      const lbl = document.createElement("label");
      lbl.htmlFor = "codigo-parear";
      lbl.textContent = "Código do aplicativo";
      const input = document.createElement("input");
      input.id = "codigo-parear";
      input.type = "text";
      input.className = "fb-input";
      input.placeholder = "Ex.: K7P-4QX";
      input.maxLength = 12;
      input.autocomplete = "off";
      input.style.textTransform = "uppercase";
      const errEl = document.createElement("p");
      errEl.className = "fb-erro-campo";
      errEl.hidden = true;
      campo.append(lbl, input, errEl);

      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      ac.style.marginTop = "4px";
      const btn = document.createElement("button");
      btn.type = "submit";
      btn.className = "fb-btn fb-btn-primario";
      btn.textContent = "Iniciar pareamento";
      const linkAval = document.createElement("a");
      linkAval.className = "fb-btn fb-btn-secundario";
      linkAval.href = F.linkComExemplo("/avaliacoes/#avaliar");
      linkAval.textContent = "Avaliar direto pelo site";
      ac.append(btn, linkAval);

      form.append(campo, ac);
      form.addEventListener("submit", async (e) => {
        e.preventDefault();
        errEl.hidden = true;
        mostrarAlerta(null, "");
        const cod = input.value.trim().toUpperCase();
        if (!cod) { errEl.textContent = "Digite o código exibido no Otimizador."; errEl.hidden = false; return; }
        btn.disabled = true;
        try {
          rascunho = await F.api.postRascunhoParear(cod);
          renderizar();
        } catch (err) {
          btn.disabled = false;
          if (err.campo === "codigo") { errEl.textContent = F.textoErroAmigavel(err); errEl.hidden = false; }
          else await tratarErroAcao(err);
        }
      });

      card.append(h2, p, form);
      palcoEl.append(card);
      return;
    }

    // Passo 1b: pareamento_pendente — PROIBIDO exibir conteúdo da avaliação antes do Sim no app!
    if (rascunho.estado === "pareamento_pendente" || rascunho.estado === "criado") {
      card.append(criarPassos(1));
      const h2 = document.createElement("h2");
      h2.style.margin = "0";
      h2.textContent = "Confirme o número no Otimizador";

      const p = document.createElement("p");
      p.style.margin = "0";
      p.textContent = "No Otimizador, confirme que este número aparece na tela do navegador:";

      const numBox = document.createElement("div");
      const num = document.createElement("div");
      num.className = "fb-numero-pareamento";
      num.id = "numero-pareamento-valor";
      num.textContent = rascunho.numero_pareamento || "--";
      numBox.append(num);

      const meta = document.createElement("p");
      meta.className = "fb-ajuda";
      meta.style.margin = "0";
      meta.textContent = `Código do pedido: ${rascunho.codigo || "—"}` +
        (rascunho.expira_em ? ` · Expira em ${F.formatarData(rascunho.expira_em, true)}.` : "") +
        " Por segurança, nenhum detalhe da sua avaliação aparece aqui antes da aprovação no aplicativo.";

      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      ac.style.marginTop = "4px";
      ac.append(criarBotaoCancelar(rascunho.versao));

      card.append(h2, p, numBox, meta, ac);
      palcoEl.append(card);
      iniciarPoll();
      return;
    }

    // Passo 2: aberto (app aprovou o pareamento) — mostrar código, prévia e autorização
    if (rascunho.estado === "aberto") {
      pararPoll();
      card.append(criarPassos(2));
      const h2 = document.createElement("h2");
      h2.style.margin = "0";
      h2.textContent = "Revise e autorize a publicação";

      const confCod = document.createElement("div");
      confCod.style.display = "flex";
      confCod.style.flexWrap = "wrap";
      confCod.style.alignItems = "center";
      confCod.style.gap = "10px";
      const lblCod = document.createElement("span");
      lblCod.textContent = "Confira se é o mesmo código do Otimizador:";
      const codEl = document.createElement("span");
      codEl.className = "fb-codigo-destaque";
      codEl.textContent = rascunho.codigo || "";
      confCod.append(lblCod, codEl);

      // Prévia da avaliação vinda do app (somente disponível em aberto)
      const prev = document.createElement("div");
      prev.className = "fb-previa";
      const pt = document.createElement("p");
      pt.className = "fb-previa-titulo";
      pt.textContent = "Avaliação preparada no aplicativo";
      const st = F.criarEstrelasLeitura(rascunho.nota || 0, { tamanho: 20 });
      const txt = document.createElement("p");
      txt.className = rascunho.texto ? "fb-comentario" : "fb-sem-comentario";
      txt.textContent = rascunho.texto || "Avaliação apenas com nota (sem comentário).";
      prev.append(pt, st, txt);

      card.append(h2, confCod, prev);

      if (rascunho.vai_substituir) {
        const sub = document.createElement("div");
        sub.className = "fb-alerta fb-alerta-aviso";
        sub.style.margin = "0";
        const nSub = rascunho.vai_substituir.nota;
        sub.textContent = `Esta avaliação vai substituir a sua de ${nSub} ${nSub === 1 ? "estrela" : "estrelas"} de ${F.formatarDiaMes(rascunho.vai_substituir.criada_em)}.`;
        card.append(sub);
      }

      const googleDisponivel = provedores.includes("google");
      if (!sessao?.logado) {
        const inf = document.createElement("div");
        inf.className = "fb-alerta fb-alerta-info";
        inf.style.margin = "0";
        inf.textContent = googleDisponivel
          ? "Entre com sua conta Google para escolher seu nome público e autorizar a publicação. Ao voltar, continuaremos exatamente deste passo."
          : "O login com Google está indisponível neste momento. Sua avaliação continua salva de forma privada com a equipe.";
        card.append(inf);

        const ac = document.createElement("div");
        ac.className = "fb-estado-acoes";
        ac.style.marginTop = "4px";
        if (googleDisponivel) ac.append(criarBotaoGoogleConfirmar());
        ac.append(criarBotaoCancelar(rascunho.versao));
        card.append(ac);
      } else {
        const form = document.createElement("form");
        form.className = "fb-form";
        form.noValidate = true;

        const cNome = document.createElement("div");
        cNome.className = "fb-campo";
        const lNome = document.createElement("label");
        lNome.htmlFor = "conf-nome";
        lNome.textContent = "Nome público *";
        const inNome = document.createElement("input");
        inNome.id = "conf-nome";
        inNome.type = "text";
        inNome.className = "fb-input";
        inNome.maxLength = 40;
        inNome.placeholder = "Ex.: Marina T.";
        inNome.value = rascunho.nome_escolhido || sessao.usuario?.nome || "";
        const errNome = document.createElement("p");
        errNome.className = "fb-erro-campo";
        errNome.hidden = true;
        cNome.append(lNome, inNome, errNome);

        const lblAuth = document.createElement("label");
        lblAuth.className = "fb-check";
        const cbAuth = document.createElement("input");
        cbAuth.type = "checkbox";
        cbAuth.id = "conf-autorizo";
        const spAuth = document.createElement("span");
        spAuth.textContent = "Autorizo publicar esta avaliação com este nome.";
        lblAuth.append(cbAuth, spAuth);

        const ac = document.createElement("div");
        ac.className = "fb-estado-acoes";
        ac.style.marginTop = "4px";
        const btnCont = document.createElement("button");
        btnCont.type = "submit";
        btnCont.className = "fb-btn fb-btn-primario";
        btnCont.textContent = "Continuar";
        btnCont.disabled = true;
        cbAuth.addEventListener("change", () => { btnCont.disabled = !cbAuth.checked; });
        inNome.addEventListener("input", () => { errNome.hidden = true; });
        ac.append(btnCont, criarBotaoCancelar(rascunho.versao));

        form.append(cNome, lblAuth, ac);
        form.addEventListener("submit", async (e) => {
          e.preventDefault();
          errNome.hidden = true;
          mostrarAlerta(null, "");
          const nome = inNome.value.trim();
          const eNome = F.validarNomePublico(nome);
          if (eNome) { errNome.textContent = eNome; errNome.hidden = false; return; }
          if (!cbAuth.checked) return;
          btnCont.disabled = true;
          try {
            rascunho = await F.api.postRascunhoAutorizar(rascunho.versao, nome, true);
            renderizar();
          } catch (err) {
            btnCont.disabled = !cbAuth.checked;
            if (err.campo === "nome") { errNome.textContent = F.textoErroAmigavel(err); errNome.hidden = false; }
            else await tratarErroAcao(err);
          }
        });
        card.append(form);
      }

      palcoEl.append(card);
      return;
    }

    // Passo 3: autorizado_no_site -> aguardar confirmação final no aplicativo
    if (rascunho.estado === "autorizado_no_site") {
      card.append(criarPassos(3));
      const h2 = document.createElement("h2");
      h2.style.margin = "0";
      h2.textContent = "Volte ao Otimizador e clique em Confirmar";
      const p = document.createElement("p");
      p.style.margin = "0";
      p.textContent = `Autorização registrada como "${rascunho.nome_escolhido || sessao?.usuario?.nome || ""}". A avaliação só será ligada à sua conta após a confirmação final no próprio aplicativo.`;
      const nota = document.createElement("p");
      nota.className = "fb-ajuda";
      nota.style.margin = "0";
      nota.textContent = "Esta página verifica automaticamente a cada 3 segundos enquanto estiver visível. Se você alterar a conta ou o nome antes de confirmar, a autorização anterior deixa de valer.";
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      ac.style.marginTop = "4px";
      ac.append(criarBotaoCancelar(rascunho.versao));
      card.append(h2, p, nota, ac);
      palcoEl.append(card);
      iniciarPoll();
      return;
    }

    // Estados terminais: confirmado, cancelado, expirado
    pararPoll();
    if (rascunho.estado === "confirmado") {
      card.append(criarPassos(4));
      const ok = document.createElement("div");
      ok.className = "fb-alerta fb-alerta-sucesso";
      ok.style.margin = "0";
      ok.textContent = "Pronto! Sua avaliação foi confirmada no Otimizador e aparece no site depois de conferida pela equipe.";
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      const a1 = document.createElement("a");
      a1.className = "fb-btn fb-btn-primario";
      a1.href = F.linkComExemplo("/avaliacoes/");
      a1.textContent = "Ver avaliações";
      const a2 = document.createElement("a");
      a2.className = "fb-btn fb-btn-secundario";
      a2.href = F.linkComExemplo("/minha-conta/");
      a2.textContent = "Ir para Minha conta";
      ac.append(a1, a2);
      card.append(ok, ac);
    } else if (rascunho.estado === "cancelado") {
      const av = document.createElement("div");
      av.className = "fb-alerta fb-alerta-aviso";
      av.style.margin = "0";
      av.textContent = "Publicação cancelada. Sua avaliação continua com a equipe, só que privada.";
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      const a1 = document.createElement("a");
      a1.className = "fb-btn fb-btn-primario";
      a1.href = F.linkComExemplo("/avaliacoes/");
      a1.textContent = "Voltar para avaliações";
      ac.append(a1);
      card.append(av, ac);
    } else {
      const ex = document.createElement("div");
      ex.className = "fb-alerta fb-alerta-erro";
      ex.style.margin = "0";
      ex.textContent = "Este pedido expirou. Sua avaliação chegou à equipe como privada. Para publicar, envie de novo pelo app ou avalie por aqui.";
      const ac = document.createElement("div");
      ac.className = "fb-estado-acoes";
      const a1 = document.createElement("a");
      a1.className = "fb-btn fb-btn-primario";
      a1.href = F.linkComExemplo("/avaliacoes/#avaliar");
      a1.textContent = "Avaliar pelo site";
      ac.append(a1);
      card.append(ex, ac);
    }
    palcoEl.append(card);
  }

  function montarSimuladorLocal() {
    if (!F.MODO_EXEMPLO || !F.demo || !simEl) return;
    const box = document.createElement("aside");
    box.className = "fb-simulador-app";
    const h3 = document.createElement("h3");
    h3.textContent = "Simulador do aplicativo (exclusivo ?exemplo=1 em localhost)";
    const p = document.createElement("p");
    p.textContent = "Simule as ações do lado do Otimizador Windows para auditar todo o fluxo da ponte, incluindo 409 estado_mudou e expiração.";
    const ac = document.createElement("div");
    ac.className = "fb-simulador-acoes";

    const addBtn = (rotulo, fn) => {
      const b = document.createElement("button");
      b.type = "button";
      b.textContent = rotulo;
      b.addEventListener("click", fn);
      ac.append(b);
    };

    addBtn("1. Abrir do app (#r=…)", async () => {
      mostrarAlerta(null, "");
      rascunho = await F.demo.appAbrirPorFragmento();
      renderizar();
    });
    addBtn("2. App aprova número (Sim)", async () => {
      mostrarAlerta(null, "");
      rascunho = await F.demo.appAprovarPareamento();
      renderizar();
    });
    addBtn("3. App confirma publicação", async () => {
      mostrarAlerta(null, "");
      const res = await F.demo.appConfirmarFinal();
      if (res) { rascunho = res; renderizar(); }
      else F.avisarToast("Autorize no site primeiro (passo 2).");
    });
    addBtn("Simular 409 estado_mudou", async () => {
      await F.demo.appSimularConcorrencia409();
      F.avisarToast("Versão alterada no servidor — a próxima ação receberá 409 estado_mudou.");
    });
    addBtn("Simular expiração", async () => {
      rascunho = await F.demo.appExpirar();
      renderizar();
    });
    addBtn("Recusar no app", async () => {
      await F.demo.appRecusarPareamento();
      rascunho = null;
      mostrarAlerta("aviso", "Pareamento recusado no aplicativo.");
      renderizar();
    });
    addBtn("Reiniciar fluxo", async () => {
      await F.demo.appResetar();
      rascunho = null;
      mostrarAlerta(null, "");
      renderizar();
    });

    box.append(h3, p, ac);
    simEl.append(box);
  }

  async function iniciar() {
    // Tirar o fragmento da barra antes da primeira espera, mesmo se a rede falhar.
    let fragRascunho = null;
    if (location.hash && location.hash.startsWith("#r=")) {
      const bruto = location.hash.slice(3);
      history.replaceState(null, "", location.pathname + location.search);
      try {
        fragRascunho = decodeURIComponent(bruto);
      } catch {
        mostrarAlerta("erro", "Link inválido. Abra o link novamente pelo Otimizador.");
      }
    } else {
      const ret = F.lerRetornoLogin();
      if (ret) mostrarAlerta(ret.codigo === "cancelado" ? "aviso" : "erro", ret.mensagem);
    }

    const [prov, sess] = await Promise.all([
      F.api.getProvedores().catch(() => ({ provedores: [] })),
      F.api.getSessao().catch(() => ({ logado: false, usuario: null, csrf: "" })),
    ]);
    provedores = Array.isArray(prov?.provedores) ? prov.provedores : [];
    sessao = sess;

    // Contrato §10.4 passo 1: SEMPRE começar com GET /rascunhos/atual
    try {
      rascunho = await F.api.getRascunhoAtual();
    } catch (err) {
      if (err.status === 404 && fragRascunho) {
        try {
          rascunho = await F.api.postRascunhoAbrir(fragRascunho);
        } catch (errAbrir) {
          await tratarErroAcao(errAbrir);
        }
      } else if (err.status !== 404) {
        await tratarErroAcao(err);
      }
    }

    montarSimuladorLocal();
    renderizar();
  }

  iniciar();
})();
