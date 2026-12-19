/* Otimizador VencerDigital — Página /acompanhar/ (Contrato §7 e §10.5)
 * Comprovante vive exclusivamente na memória desta página (nunca em storage, cookie ou URL).
 */
(() => {
  "use strict";

  const F = window.OtzFeedback;
  if (!F) return;

  F.iniciarEstruturaSubpagina();
  const mainEl = document.getElementById("conteudo-acompanhar");
  F.renderizarFaixaDemo(mainEl);

  const form = document.getElementById("form-acompanhar");
  const input = document.getElementById("campo-comprovante");
  const erroEl = document.getElementById("erro-comprovante");
  const btnConsultar = document.getElementById("btn-consultar");
  const resEl = document.getElementById("acomp-resultado");
  const demoAtalhos = document.getElementById("acomp-demo-atalhos");

  let regras = F.REGRAS_PADRAO;
  let comprovanteEmMemoria = null;
  let idemExcluir = F.gerarIdempotencyKey();

  F.api.getRegras().then((r) => { regras = r; }).catch(() => {});
  // Obter sessão para manter csrf válido caso já haja cookie de sessão neste navegador
  F.api.getSessao().catch(() => {});

  if (F.MODO_EXEMPLO && demoAtalhos) {
    const wrap = document.createElement("div");
    wrap.className = "fb-simulador-app";
    wrap.style.marginTop = "4px";
    const h3 = document.createElement("h3");
    h3.textContent = "Códigos sintéticos de teste (exclusivo ?exemplo=1)";
    const ac = document.createElement("div");
    ac.className = "fb-simulador-acoes";

    const add = (rot, comp) => {
      const b = document.createElement("button");
      b.type = "button";
      b.textContent = rot;
      b.addEventListener("click", () => {
        input.value = comp;
        erroEl.hidden = true;
      });
      ac.append(b);
    };
    add("Preencher sugestão implementada (anônima)", "OTZ1-Qm9nVXNlclRlc3RlU2ludGV0aWNvMDAwMDAwMDAwMDA-3MIE");
    add("Preencher avaliação ligada a conta (403 ao apagar)", "OTZ1-AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8-MMG4");
    wrap.append(h3, ac);
    demoAtalhos.append(wrap);
  }

  function renderizarFeedback(fb, comprovante) {
    resEl.textContent = "";
    const card = document.createElement("article");
    card.className = "fb-ponte-card";

    const topo = document.createElement("div");
    topo.className = "fb-card-topo";
    const badges = document.createElement("div");
    badges.className = "fb-badges";

    const bTipo = document.createElement("span");
    bTipo.className = "fb-badge";
    bTipo.textContent = F.ROTULOS_TIPO[fb.tipo] || fb.tipo;

    const atd = F.infoAtendimento(fb);
    const bAtd = document.createElement("span");
    bAtd.className = "fb-badge " + (fb.estado_atendimento === "implementado" || fb.estado_atendimento === "resolvido" ? "fb-badge-verde" : "fb-badge-amber");
    bAtd.textContent = atd.etiqueta;
    badges.append(bTipo, bAtd);

    topo.append(badges);
    if (fb.nota) topo.append(F.criarEstrelasLeitura(fb.nota, { tamanho: 18 }));
    card.append(topo);

    const datas = document.createElement("div");
    datas.className = "fb-meta-data";
    datas.style.marginTop = "0";
    datas.textContent = `Enviado em ${F.formatarData(fb.criado_em, true)} · Última atualização: ${F.formatarData(fb.atualizado_em, true)}`;
    card.append(datas);

    const estPub = document.createElement("div");
    estPub.className = "fb-alerta fb-alerta-info";
    estPub.style.margin = "0";
    estPub.textContent = F.textoEstadoPublicacao(fb, regras?.motivos);
    card.append(estPub);

    if (atd.destaque) {
      const dest = document.createElement("div");
      dest.className = "fb-alerta fb-alerta-sucesso";
      dest.style.margin = "0";
      dest.textContent = atd.destaque;
      card.append(dest);
    }

    if (fb.texto) {
      const p = document.createElement("p");
      p.className = "fb-comentario";
      p.style.margin = "0";
      p.textContent = fb.texto;
      card.append(p);
    }

    // Respostas da equipe
    const respBox = document.createElement("div");
    respBox.style.display = "grid";
    respBox.style.gap = "12px";
    if (Array.isArray(fb.respostas) && fb.respostas.length) {
      for (const r of fb.respostas) {
        const item = document.createElement("div");
        item.className = "fb-resposta";
        item.style.marginTop = "0";
        const rt = document.createElement("div");
        rt.className = "fb-resposta-topo";
        const sl = document.createElement("span");
        sl.className = "fb-resposta-selo";
        sl.textContent = r.publica ? "Resposta pública da VencerDigital" : "Resposta da equipe VencerDigital";
        const rd = document.createElement("span");
        rd.className = "fb-resposta-data";
        rd.textContent = r.editada_em ? `Editada em ${F.formatarData(r.editada_em)}` : F.formatarData(r.criada_em);
        rt.append(sl, rd);
        const rx = document.createElement("p");
        rx.className = "fb-resposta-texto";
        rx.textContent = r.texto;
        item.append(rt, rx);
        respBox.append(item);
      }
    } else {
      const sem = document.createElement("p");
      sem.className = "fb-ajuda";
      sem.style.margin = "0";
      sem.textContent = "Ainda não há resposta da equipe para este envio.";
      respBox.append(sem);
    }
    card.append(respBox);

    // Exclusão (com confirmação explícita; trata 403 gerenciado_pela_conta)
    const acoesBox = document.createElement("div");
    acoesBox.style.borderTop = "1px solid rgba(11,31,77,.10)";
    acoesBox.style.paddingTop = "16px";

    const erroEx = document.createElement("div");
    erroEx.hidden = true;
    erroEx.style.marginBottom = "12px";
    acoesBox.append(erroEx);

    if (fb.gerenciado_pela_conta) {
      const inf = document.createElement("p");
      inf.className = "fb-ajuda";
      inf.style.margin = "0 0 12px";
      inf.textContent = "Este envio está vinculado à sua conta. Para editar, retirar do ar ou apagar, acesse Minha conta.";
      const link = document.createElement("a");
      link.className = "fb-btn fb-btn-secundario";
      link.href = F.linkComExemplo("/minha-conta/");
      link.textContent = "Gerenciar em Minha conta";
      acoesBox.append(inf, link);
    } else {
      const btnApagar = document.createElement("button");
      btnApagar.type = "button";
      btnApagar.className = "fb-btn fb-btn-perigo";
      btnApagar.textContent = "Apagar envio";

      const confirmWrap = document.createElement("div");
      confirmWrap.hidden = true;
      confirmWrap.className = "fb-alerta fb-alerta-aviso";
      confirmWrap.style.margin = "0";
      const msgC = document.createElement("p");
      msgC.style.margin = "0 0 12px";
      msgC.textContent = "Tem certeza? O texto, o contato, as respostas e o código de acompanhamento serão apagados definitivamente.";
      const rowC = document.createElement("div");
      rowC.className = "fb-estado-acoes";
      rowC.style.marginTop = "0";

      const btnConf = document.createElement("button");
      btnConf.type = "button";
      btnConf.className = "fb-btn fb-btn-perigo";
      btnConf.textContent = "Sim, apagar definitivamente";

      const btnCanc = document.createElement("button");
      btnCanc.type = "button";
      btnCanc.className = "fb-btn fb-btn-secundario";
      btnCanc.textContent = "Manter envio";

      btnApagar.addEventListener("click", () => {
        btnApagar.hidden = true;
        confirmWrap.hidden = false;
      });
      btnCanc.addEventListener("click", () => {
        confirmWrap.hidden = true;
        btnApagar.hidden = false;
      });
      btnConf.addEventListener("click", async () => {
        btnConf.disabled = true;
        erroEx.hidden = true;
        try {
          await F.api.postExcluirAcompanhamento(comprovante, idemExcluir);
          idemExcluir = F.gerarIdempotencyKey();
          comprovanteEmMemoria = null;
          input.value = "";
          resEl.textContent = "";
          const ok = document.createElement("div");
          ok.className = "fb-alerta fb-alerta-sucesso";
          ok.textContent = "Envio apagado com sucesso. O código de acompanhamento deixou de existir.";
          resEl.append(ok);
          F.avisarToast("Envio apagado.");
        } catch (err) {
          btnConf.disabled = false;
          erroEx.hidden = false;
          erroEx.className = "fb-alerta fb-alerta-erro";
          erroEx.textContent = F.textoErroAmigavel(err);
        }
      });

      rowC.append(btnConf, btnCanc);
      confirmWrap.append(msgC, rowC);
      acoesBox.append(btnApagar, confirmWrap);
    }

    card.append(acoesBox);
    resEl.append(card);
  }

  input.addEventListener("input", () => { erroEl.hidden = true; });

  form.addEventListener("submit", async (e) => {
    e.preventDefault();
    erroEl.hidden = true;
    resEl.textContent = "";

    const valid = F.validarComprovante(input.value);
    if (!valid.valido) {
      erroEl.textContent = valid.motivo;
      erroEl.hidden = false;
      input.focus();
      return;
    }

    comprovanteEmMemoria = valid.comprovante;
    btnConsultar.disabled = true;
    try {
      const dados = await F.api.postConsultarAcompanhamento([comprovanteEmMemoria]);
      if (!dados.itens || !dados.itens.length) {
        const av = document.createElement("div");
        av.className = "fb-estado-box";
        const h = document.createElement("h3");
        h.textContent = "Envio não encontrado";
        const p = document.createElement("p");
        p.textContent = "Não localizamos nenhum envio ativo para este código. Ele pode ter sido digitado incorretamente, revogado ou apagado.";
        av.append(h, p);
        resEl.append(av);
      } else {
        renderizarFeedback(dados.itens[0].feedback, comprovanteEmMemoria);
      }
    } catch (err) {
      const av = document.createElement("div");
      av.className = "fb-alerta fb-alerta-erro";
      av.setAttribute("role", "alert");
      av.textContent = F.textoErroAmigavel(err);
      resEl.append(av);
    } finally {
      btnConsultar.disabled = false;
    }
  });
})();
