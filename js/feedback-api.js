/* Otimizador VencerDigital — Cliente da API de Feedback v2 (Contrato F1.2 + [F4])
 * Regras de segurança:
 *  - Nenhum segredo OAuth ou SDK de terceiro no JavaScript.
 *  - Comprovantes e credenciais vivem APENAS em memória (nunca localStorage, sessionStorage, IndexedDB, cookie ou URL).
 *  - Modo demonstração local (?exemplo=1) restrito estritamente a localhost / 127.0.0.1.
 *  - Em qualquer outro ambiente ou sem ?exemplo=1, falhas da API nunca são substituídas por exemplos.
 */
(() => {
  "use strict";

  const API_BASE = "/api/v2";
  const HOST_LOCAL = location.hostname === "localhost" || location.hostname === "127.0.0.1";
  const PARAMS = new URLSearchParams(location.search);
  const MODO_EXEMPLO = HOST_LOCAL && PARAMS.get("exemplo") === "1";
  const CENARIO_INICIAL = MODO_EXEMPLO ? (PARAMS.get("cenario") || "normal") : null;
  const REDUZIDO_MQ = matchMedia("(prefers-reduced-motion: reduce)");

  /* ---------- 1. Criptografia pura para comprovante RFC 4648 (idêntica a vetores-comprovante.json) ---------- */
  const A32 = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
  const B64U = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_";
  const B64U_INV = new Int16Array(128).fill(-1);
  for (let i = 0; i < B64U.length; i++) B64U_INV[B64U.charCodeAt(i)] = i;

  const SHA_K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
  ]);

  function sha256Bytes(bytes) {
    const len = bytes.length;
    const bitLen = len * 8;
    const padLen = ((len + 9 + 63) >> 6) << 6;
    const buf = new Uint8Array(padLen);
    buf.set(bytes);
    buf[len] = 0x80;
    const view = new DataView(buf.buffer);
    view.setUint32(padLen - 8, Math.floor(bitLen / 0x100000000), false);
    view.setUint32(padLen - 4, bitLen >>> 0, false);

    let h0 = 0x6a09e667, h1 = 0xbb67ae85, h2 = 0x3c6ef372, h3 = 0xa54ff53a;
    let h4 = 0x510e527f, h5 = 0x9b05688c, h6 = 0x1f83d9ab, h7 = 0x5be0cd19;
    const w = new Uint32Array(64);
    const rotr = (x, n) => (x >>> n) | (x << (32 - n));

    for (let off = 0; off < padLen; off += 64) {
      for (let i = 0; i < 16; i++) w[i] = view.getUint32(off + i * 4, false);
      for (let i = 16; i < 64; i++) {
        const s0 = rotr(w[i - 15], 7) ^ rotr(w[i - 15], 18) ^ (w[i - 15] >>> 3);
        const s1 = rotr(w[i - 2], 17) ^ rotr(w[i - 2], 19) ^ (w[i - 2] >>> 10);
        w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
      }
      let a = h0, b = h1, c = h2, d = h3, e = h4, f = h5, g = h6, h = h7;
      for (let i = 0; i < 64; i++) {
        const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
        const ch = (e & f) ^ (~e & g);
        const t1 = (h + S1 + ch + SHA_K[i] + w[i]) >>> 0;
        const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
        const maj = (a & b) ^ (a & c) ^ (b & c);
        const t2 = (S0 + maj) >>> 0;
        h = g; g = f; f = e; e = (d + t1) >>> 0;
        d = c; c = b; b = a; a = (t1 + t2) >>> 0;
      }
      h0 = (h0 + a) >>> 0; h1 = (h1 + b) >>> 0; h2 = (h2 + c) >>> 0; h3 = (h3 + d) >>> 0;
      h4 = (h4 + e) >>> 0; h5 = (h5 + f) >>> 0; h6 = (h6 + g) >>> 0; h7 = (h7 + h) >>> 0;
    }
    const out = new Uint8Array(32);
    const ov = new DataView(out.buffer);
    [h0, h1, h2, h3, h4, h5, h6, h7].forEach((val, idx) => ov.setUint32(idx * 4, val, false));
    return out;
  }

  function encodeBase64Url(bytes) {
    let out = "";
    for (let i = 0; i < bytes.length; i += 3) {
      const b0 = bytes[i];
      const b1 = i + 1 < bytes.length ? bytes[i + 1] : 0;
      const b2 = i + 2 < bytes.length ? bytes[i + 2] : 0;
      out += B64U[b0 >> 2];
      out += B64U[((b0 & 3) << 4) | (b1 >> 4)];
      if (i + 1 < bytes.length) out += B64U[((b1 & 15) << 2) | (b2 >> 6)];
      if (i + 2 < bytes.length) out += B64U[b2 & 63];
    }
    return out;
  }

  function decodeBase64Url(str) {
    if (typeof str !== "string" || !str.length || str.length % 4 === 1) return null;
    const out = new Uint8Array(Math.floor((str.length * 3) / 4));
    let pos = 0;
    for (let i = 0; i < str.length; i += 4) {
      const c0 = str.charCodeAt(i);
      const c1 = str.charCodeAt(i + 1);
      const v0 = c0 < 128 ? B64U_INV[c0] : -1;
      const v1 = c1 < 128 ? B64U_INV[c1] : -1;
      if (v0 < 0 || v1 < 0) return null;
      const has2 = i + 2 < str.length;
      const has3 = i + 3 < str.length;
      const v2 = has2 ? (str.charCodeAt(i + 2) < 128 ? B64U_INV[str.charCodeAt(i + 2)] : -1) : 0;
      const v3 = has3 ? (str.charCodeAt(i + 3) < 128 ? B64U_INV[str.charCodeAt(i + 3)] : -1) : 0;
      if ((has2 && v2 < 0) || (has3 && v3 < 0)) return null;
      out[pos++] = (v0 << 2) | (v1 >> 4);
      if (has2) out[pos++] = ((v1 & 15) << 4) | (v2 >> 2);
      if (has3) out[pos++] = ((v2 & 3) << 6) | v3;
    }
    return out;
  }

  function encodeBase32(bytes) {
    let bits = 0, val = 0, out = "";
    for (const b of bytes) {
      val = (val << 8) | b;
      bits += 8;
      while (bits >= 5) {
        out += A32[(val >>> (bits - 5)) & 31];
        bits -= 5;
      }
    }
    if (bits > 0) out += A32[(val << (5 - bits)) & 31];
    return out;
  }

  function montarComprovante(bytes) {
    if (!(bytes instanceof Uint8Array) || bytes.length !== 32) throw new Error("Credencial exige 32 bytes.");
    const texto = encodeBase64Url(bytes);
    const conf = encodeBase32(sha256Bytes(bytes)).slice(0, 4);
    return `OTZ1-${texto}-${conf}`;
  }

  function gerarCredencialEComprovante() {
    const bytes = new Uint8Array(32);
    crypto.getRandomValues(bytes);
    const credencial = encodeBase64Url(bytes);
    const comprovante = montarComprovante(bytes);
    return { credencial, comprovante };
  }

  function validarComprovante(texto) {
    const limpo = String(texto || "").trim();
    const m = /^OTZ1-([A-Za-z0-9_-]{43})-([A-Z2-7]{4})$/.exec(limpo);
    if (!m) return { valido: false, motivo: "Formato inválido. O código começa com OTZ1- e termina com 4 letras/números maiúsculos." };
    const bytes = decodeBase64Url(m[1]);
    if (!bytes || bytes.length !== 32 || encodeBase64Url(bytes) !== m[1]) {
      return { valido: false, motivo: "O código contém caracteres incorretos. Confira se copiou por inteiro." };
    }
    const esperado = encodeBase32(sha256Bytes(bytes)).slice(0, 4);
    if (esperado !== m[2]) {
      return { valido: false, motivo: "A conferência do código não bate. Verifique se não faltou ou trocou alguma letra." };
    }
    return { valido: true, comprovante: limpo, credencial: m[1] };
  }

  function gerarIdempotencyKey() {
    if (typeof crypto.randomUUID === "function") return crypto.randomUUID();
    const b = new Uint8Array(16);
    crypto.getRandomValues(b);
    b[6] = (b[6] & 0x0f) | 0x40;
    b[8] = (b[8] & 0x3f) | 0x80;
    const h = [...b].map((x) => x.toString(16).padStart(2, "0")).join("");
    return `${h.slice(0, 8)}-${h.slice(8, 12)}-${h.slice(12, 16)}-${h.slice(16, 20)}-${h.slice(20)}`;
  }

  /* ---------- 2. Regras de domínio, formatação e textos oficiais do contrato ---------- */
  const REGRAS_PADRAO = {
    motivos: [
      { codigo: "dados_pessoais", nome: "continha dados pessoais", mensagem_publica: "Comentário removido: continha dados pessoais." },
      { codigo: "ofensa", nome: "linguagem ofensiva", mensagem_publica: "Comentário removido: linguagem ofensiva." },
      { codigo: "fora_do_tema", nome: "não fala do Otimizador", mensagem_publica: "Comentário removido: não fala do Otimizador." },
      { codigo: "ilegal", nome: "conteúdo ilegal", mensagem_publica: null },
      { codigo: "spam", nome: "propaganda ou spam", mensagem_publica: null },
      { codigo: "duplicada", nome: "avaliação repetida", mensagem_publica: null },
      { codigo: "conflito_de_interesse", nome: "conflito de interesse", mensagem_publica: null },
    ],
    conferencia_dias_uteis: 3,
    texto_regras:
      'Uma avaliação por conta. A equipe confere antes de publicar. Nota baixa ou crítica nunca é motivo para esconder uma avaliação. A equipe da VencerDigital não avalia o próprio produto. "Enviada pelo aplicativo" quer dizer que a avaliação começou no Otimizador, não que a instalação foi verificada.',
  };

  const ROTULOS_TIPO = {
    avaliacao: "Avaliação",
    sugestao: "Sugestão",
    problema: "Relatar problema",
    reclamacao: "Reclamação",
    elogio: "Elogio",
  };

  const MESES = ["jan.", "fev.", "mar.", "abr.", "mai.", "jun.", "jul.", "ago.", "set.", "out.", "nov.", "dez."];
  function formatarData(iso, comHora = false) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    const base = `${d.getDate()} de ${MESES[d.getMonth()]} de ${d.getFullYear()}`;
    if (!comHora) return base;
    const hh = String(d.getHours()).padStart(2, "0");
    const mm = String(d.getMinutes()).padStart(2, "0");
    return `${base} às ${hh}:${mm}`;
  }

  function formatarDiaMes(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return `${String(d.getDate()).padStart(2, "0")}/${String(d.getMonth() + 1).padStart(2, "0")}`;
  }

  function rotuloOrigem(origem) {
    return origem === "app" ? "Enviada pelo aplicativo" : "Enviada pelo site";
  }

  function buscarMotivo(codigo, motivos) {
    const lista = Array.isArray(motivos) && motivos.length ? motivos : REGRAS_PADRAO.motivos;
    return lista.find((m) => m.codigo === codigo) || null;
  }

  function textoEstadoPublicacao(fb, motivos) {
    const mot = fb.motivo_publico ? buscarMotivo(fb.motivo_publico, motivos) : null;
    switch (fb.estado_publicacao) {
      case "privada": return "Só a equipe vê.";
      case "pendente": return "Recebida. Aparece no site depois de conferida, normalmente em até 3 dias úteis.";
      case "publicada": return "No ar no site.";
      case "publicada_sem_texto":
        return "No ar sem o comentário." + (mot?.mensagem_publica ? " " + mot.mensagem_publica : "");
      case "oculta":
        return `Fora do ar: ${mot?.nome || "motivo de moderação"}. Você pode editar e enviar de novo.`;
      case "substituida": return "Substituída pela sua avaliação mais recente.";
      case "retirada": return "Você tirou do ar.";
      default: return fb.estado_publicacao || "";
    }
  }

  function infoAtendimento(fb) {
    const mapa = {
      recebido: "Recebido",
      em_analise: "Em análise",
      planejado: "Planejado",
      em_desenvolvimento: "Em desenvolvimento",
      implementado: "Feito",
      respondido: "Respondido",
      resolvido: "Resolvido",
      encerrado: "Encerrado",
    };
    const etiqueta = mapa[fb.estado_atendimento] || fb.estado_atendimento || "Recebido";
    let destaque = null;
    if (fb.estado_atendimento === "implementado" && fb.versao_implementada) {
      destaque = fb.tipo === "problema"
        ? `Corrigido na versão ${fb.versao_implementada}. Obrigado por avisar!`
        : `Sua sugestão foi implementada na versão ${fb.versao_implementada}. Obrigado por contribuir com a evolução do Otimizador!`;
    }
    return { etiqueta, destaque };
  }

  function validarNomePublico(valor) {
    const nome = String(valor || "").trim();
    if (nome.length < 2 || nome.length > 40) return "Escolha um nome público entre 2 e 40 caracteres.";
    if (nome.includes("@")) return "Não use @ ou e-mail no nome público.";
    if (/\d{8,}/.test(nome.replace(/[\s.-]/g, ""))) return "Não inclua telefone ou sequência longa de números no nome público.";
    if (/https?:\/\/|www\.|\.(com|br|net|org|io)\b/i.test(nome)) return "Não use links no nome público.";
    return null;
  }

  function textoErroAmigavel(err) {
    if (!err) return "Não foi possível concluir agora. Tente novamente.";
    if (err.status === 429) {
      const seg = Number(err.retryAfter) || 120;
      const min = Math.max(1, Math.ceil(seg / 60));
      if (err.codigo === "limite_origem") return `Muitos envios desta rede agora. Tente novamente em ${min} minuto${min > 1 ? "s" : ""}.`;
      return `Muitas tentativas agora. Tente de novo em ${min} minuto${min > 1 ? "s" : ""}.`;
    }
    if (err.codigo === "envio_rapido") return "Aguarde alguns segundos antes de enviar e tente novamente.";
    if (err.codigo === "reautenticar") return "Esta ação exige confirmação recente de login (últimos 10 minutos). Entre novamente com o Google para continuar.";
    if (err.codigo === "nao_autenticado") return "Você precisa estar conectado com sua conta para realizar esta ação.";
    if (err.codigo === "gerenciado_pela_conta") return "Este envio está vinculado à sua conta. Gerencie pela página Minha conta.";
    if (err.codigo === "rascunho_em_uso") return "Este pedido já foi aberto em outro navegador.";
    if (err.codigo === "rascunho_expirado") return "Este pedido expirou. Sua avaliação chegou à equipe como privada. Para publicar, envie de novo pelo app ou avalie por aqui.";
    if (err.codigo === "estado_mudou") return "O estado mudou em outra aba ou no aplicativo. Atualizamos a tela para você conferir.";
    if (err.mensagem) return err.mensagem;
    return "Não foi possível conectar ao serviço agora. Tente novamente em instantes.";
  }

  /* ---------- 3. Estrelas SVG proporcionais (somente leitura) e interativas ---------- */
  const ESTRELA_PATH = "M12 2.4l2.92 5.92 6.53.95-4.72 4.6 1.11 6.51L12 17.31 6.16 20.38l1.11-6.51-4.72-4.6 6.53-.95L12 2.4z";
  let estrelaUid = 0;

  function criarEstrelasLeitura(nota, { tamanho = 18, grande = false } = {}) {
    const val = Math.max(0, Math.min(5, Number(nota) || 0));
    const wrap = document.createElement("span");
    wrap.className = "fb-estrelas" + (grande ? " fb-estrelas-g" : "");
    const rotulo = Number.isInteger(val) ? `${val} de 5 estrelas` : `${val.toFixed(1).replace(".", ",")} de 5 estrelas`;
    wrap.setAttribute("role", "img");
    wrap.setAttribute("aria-label", rotulo);

    for (let i = 1; i <= 5; i++) {
      const frac = Math.max(0, Math.min(1, val - (i - 1)));
      const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      svg.setAttribute("viewBox", "0 0 24 24");
      svg.setAttribute("width", String(tamanho));
      svg.setAttribute("height", String(tamanho));
      svg.setAttribute("aria-hidden", "true");
      svg.classList.add("fb-estrela-svg");

      if (frac > 0 && frac < 1) {
        const gid = `fb-st-${++estrelaUid}`;
        const defs = document.createElementNS("http://www.w3.org/2000/svg", "defs");
        const grad = document.createElementNS("http://www.w3.org/2000/svg", "linearGradient");
        grad.setAttribute("id", gid);
        const s1 = document.createElementNS("http://www.w3.org/2000/svg", "stop");
        s1.setAttribute("offset", `${Math.round(frac * 100)}%`);
        s1.setAttribute("stop-color", "currentColor");
        const s2 = document.createElementNS("http://www.w3.org/2000/svg", "stop");
        s2.setAttribute("offset", `${Math.round(frac * 100)}%`);
        s2.setAttribute("stop-color", "var(--fb-star-empty)");
        grad.append(s1, s2);
        defs.append(grad);
        svg.append(defs);
        const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
        p.setAttribute("d", ESTRELA_PATH);
        p.setAttribute("fill", `url(#${gid})`);
        svg.append(p);
      } else {
        const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
        p.setAttribute("d", ESTRELA_PATH);
        p.setAttribute("fill", frac >= 1 ? "currentColor" : "var(--fb-star-empty)");
        svg.append(p);
      }
      wrap.append(svg);
    }
    return wrap;
  }

  function montarSeletorEstrelas(container, { valorInicial = 0, opcional = false, onChange = () => {} } = {}) {
    container.textContent = "";
    container.className = "fb-seletor-estrelas";
    container.setAttribute("role", "radiogroup");
    container.setAttribute("aria-label", opcional ? "Nota opcional de 1 a 5 estrelas" : "Selecione uma nota de 1 a 5 estrelas");

    let valor = Number(valorInicial) || 0;
    let hover = 0;
    const botoes = [];
    const textosNota = ["", "1 estrela — Muito ruim", "2 estrelas — Regular", "3 estrelas — Bom", "4 estrelas — Muito bom", "5 estrelas — Excelente"];

    const legenda = document.createElement("span");
    legenda.className = "fb-seletor-legenda";
    legenda.setAttribute("aria-live", "polite");

    const pintar = () => {
      const ativo = hover || valor;
      botoes.forEach((btn, idx) => {
        const n = idx + 1;
        btn.classList.toggle("cheia", n <= ativo);
        btn.classList.toggle("hover-alvo", hover === n);
        btn.setAttribute("aria-checked", String(valor === n));
        btn.tabIndex = (valor === n || (valor === 0 && n === 1)) ? 0 : -1;
      });
      legenda.textContent = ativo ? textosNota[ativo] : (opcional ? "Sem nota (opcional)" : "Escolha de 1 a 5 estrelas");
    };

    const definir = (novo, focar = false) => {
      valor = novo;
      pintar();
      if (focar && valor >= 1) botoes[valor - 1]?.focus();
      onChange(valor || null);
    };

    for (let n = 1; n <= 5; n++) {
      const btn = document.createElement("button");
      btn.type = "button";
      btn.className = "fb-estrela-btn";
      btn.setAttribute("role", "radio");
      btn.setAttribute("aria-label", `${n} de 5 estrelas`);
      btn.dataset.nota = String(n);
      const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
      svg.setAttribute("viewBox", "0 0 24 24");
      svg.setAttribute("width", "30");
      svg.setAttribute("height", "30");
      svg.setAttribute("aria-hidden", "true");
      const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
      p.setAttribute("d", ESTRELA_PATH);
      svg.append(p);
      btn.append(svg);

      btn.addEventListener("pointerenter", () => { hover = n; pintar(); });
      btn.addEventListener("pointerleave", () => { hover = 0; pintar(); });
      btn.addEventListener("click", () => {
        if (opcional && valor === n) definir(0, false);
        else definir(n, false);
      });
      btn.addEventListener("keydown", (e) => {
        if (e.key === "ArrowRight" || e.key === "ArrowUp") { e.preventDefault(); definir(Math.min(5, (valor || n) + 1), true); }
        else if (e.key === "ArrowLeft" || e.key === "ArrowDown") {
          e.preventDefault();
          const prox = (valor || n) - 1;
          definir(opcional && prox < 1 ? 0 : Math.max(1, prox), true);
        } else if (e.key === "Home") { e.preventDefault(); definir(1, true); }
        else if (e.key === "End") { e.preventDefault(); definir(5, true); }
        else if ((e.key === "Backspace" || e.key === "Delete") && opcional) { e.preventDefault(); definir(0, false); }
      });
      botoes.push(btn);
      container.append(btn);
    }

    container.append(legenda);
    pintar();
    return {
      getValor: () => valor || null,
      setValor: (v) => definir(Number(v) || 0, false),
    };
  }

  /* ---------- 4. Adaptador de homologação local (?exemplo=1 apenas em localhost/127.0.0.1) ---------- */
  class ErroApi extends Error {
    constructor({ status, codigo, mensagem, campo = null, dados = null, retryAfter = null }) {
      super(mensagem || codigo || `HTTP ${status}`);
      this.name = "ErroApi";
      this.status = status;
      this.codigo = codigo || "erro_rede";
      this.mensagem = mensagem || "";
      this.campo = campo;
      this.dados = dados;
      this.retryAfter = retryAfter;
    }
  }

  let csrfAtual = "";
  let sessaoVistaMs = 0;
  let demoEstado = null;
  let demoCarregando = null;

  async function carregarDemo() {
    if (demoEstado) return demoEstado;
    if (demoCarregando) return demoCarregando;
    demoCarregando = (async () => {
      const r = await fetch("/dev/fixtures-feedback.json", { cache: "no-store" });
      if (!r.ok) throw new ErroApi({ status: 503, codigo: "indisponivel", mensagem: "Fixtures locais indisponíveis." });
      const fx = await r.json();
      const cen = CENARIO_INICIAL || "normal";
      const logadoInit = cen === "logado" || cen === "reautenticar";
      const lista = cen === "vazio"
        ? []
        : cen === "poucas"
          ? fx.avaliacoes.slice(0, 3)
          : fx.avaliacoes.map((x) => ({ ...x }));

      const recalcularResumo = (itens) => {
        const dist = { "1": 0, "2": 0, "3": 0, "4": 0, "5": 0 };
        let soma = 0;
        for (const it of itens) {
          dist[String(it.nota)] = (dist[String(it.nota)] || 0) + 1;
          soma += it.nota;
        }
        const total = itens.length;
        return {
          media: total ? Number((soma / total).toFixed(1)) : null,
          total,
          distribuicao: dist,
          poucas: total > 0 && total < 5,
          atualizado_em: new Date().toISOString(),
        };
      };

      const acompanhamento = new Map(Object.entries(fx.acompanhamento_demo || {}).map(([k, v]) => [k, structuredClone(v)]));

      demoEstado = {
        cenario: cen,
        regras: fx.regras,
        provedores: cen === "sem_google" ? [] : ["google"],
        avaliacoes: lista,
        resumo: () => recalcularResumo(demoEstado.avaliacoes),
        sessao: {
          logado: logadoInit,
          usuario: logadoInit ? { nome: fx.conta_demo.nome, provedor: "google" } : null,
          csrf: "csrf_demo_local_f6_0123456789abcdef",
          tem_avaliacao: logadoInit,
          rascunho: false,
          autenticada_ha_segundos: cen === "reautenticar" ? 900 : (logadoInit ? 45 : null),
        },
        conta: { ...fx.conta_demo, tem_avaliacao: logadoInit },
        minhaAvaliacao: logadoInit ? structuredClone(fx.minha_avaliacao_demo) : null,
        meusFeedbacks: logadoInit ? structuredClone(fx.meus_feedbacks_demo) : [],
        acompanhamento,
        rascunhoBase: structuredClone(fx.rascunho_demo),
        rascunhoAtual: null,
        idempotencia: new Map(),
      };
      return demoEstado;
    })();
    return demoCarregando;
  }

  function snapshotRascunhoDemo(r, s) {
    if (!r) return null;
    const abre = r.estado === "aberto" || r.estado === "autorizado_no_site" || r.estado === "confirmado";
    return {
      estado: r.estado,
      versao: r.versao,
      codigo: r.codigo,
      nota: abre ? r.nota : null,
      texto: abre ? r.texto : null,
      numero_pareamento: r.estado === "pareamento_pendente" ? r.numero_pareamento : null,
      nome_escolhido: abre ? (r.nome_escolhido || null) : null,
      vai_substituir: abre && s.logado && r.estado !== "confirmado" ? r.vai_substituir : null,
      expira_em: r.expira_em,
    };
  }

  async function executarDemo(metodo, caminho, { corpo, idempotencyKey, query } = {}) {
    const st = await carregarDemo();
    await new Promise((res) => setTimeout(res, 110));

    if (st.cenario === "erro" && (caminho === "/avaliacoes/resumo" || caminho === "/avaliacoes" || caminho === "/feedbacks")) {
      throw new ErroApi({ status: 503, codigo: "manutencao", mensagem: "Serviço temporariamente indisponível na simulação.", retryAfter: 30 });
    }

    if (metodo === "GET" && caminho === "/regras") return st.regras;
    if (metodo === "GET" && caminho === "/provedores") return { provedores: [...st.provedores] };
    if (metodo === "GET" && caminho === "/avaliacoes/resumo") return st.resumo();

    if (metodo === "GET" && caminho === "/avaliacoes") {
      const q = query || {};
      let list = [...st.avaliacoes];
      if (q.nota) list = list.filter((x) => x.nota === Number(q.nota));
      if (String(q.com_texto) === "1") list = list.filter((x) => x.texto && x.texto.trim().length > 0);
      const ordem = q.ordem || "recentes";
      list.sort((a, b) => {
        if (ordem === "antigas") return new Date(a.criada_em) - new Date(b.criada_em);
        if (ordem === "nota_alta") return (b.nota - a.nota) || (new Date(b.criada_em) - new Date(a.criada_em));
        if (ordem === "nota_baixa") return (a.nota - b.nota) || (new Date(b.criada_em) - new Date(a.criada_em));
        return new Date(b.criada_em) - new Date(a.criada_em);
      });
      const pp = Math.max(1, Math.min(50, Number(q.por_pagina) || 10));
      const pg = Math.max(1, Number(q.pagina) || 1);
      const total = list.length;
      const paginas = Math.ceil(total / pp);
      const itens = list.slice((pg - 1) * pp, pg * pp);
      return { itens, pagina: pg, por_pagina: pp, total, paginas };
    }

    if (metodo === "GET" && caminho === "/sessao") {
      sessaoVistaMs = Date.now();
      csrfAtual = st.sessao.csrf;
      st.sessao.rascunho = Boolean(st.rascunhoAtual);
      st.sessao.tem_avaliacao = Boolean(st.sessao.logado && st.minhaAvaliacao && !["retirada", "substituida"].includes(st.minhaAvaliacao.estado_publicacao));
      return structuredClone(st.sessao);
    }

    if (metodo === "POST" && caminho === "/sair") {
      st.sessao.logado = false;
      st.sessao.usuario = null;
      st.sessao.tem_avaliacao = false;
      st.sessao.autenticada_ha_segundos = null;
      return {};
    }

    if (metodo === "GET" && caminho === "/conta") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta primeiro." });
      return {
        nome: st.sessao.usuario.nome,
        provedores: ["google"],
        criada_em: st.conta.criada_em,
        tem_avaliacao: Boolean(st.minhaAvaliacao && !["retirada", "substituida"].includes(st.minhaAvaliacao.estado_publicacao)),
      };
    }

    if (metodo === "PUT" && caminho === "/conta") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta primeiro." });
      const errNome = validarNomePublico(corpo?.nome);
      if (errNome) throw new ErroApi({ status: 400, codigo: "nome_invalido", mensagem: errNome, campo: "nome" });
      st.sessao.usuario.nome = corpo.nome.trim();
      st.conta.nome = corpo.nome.trim();
      if (st.minhaAvaliacao && !["retirada", "substituida"].includes(st.minhaAvaliacao.estado_publicacao)) {
        st.minhaAvaliacao.estado_publicacao = "pendente";
        st.minhaAvaliacao.atualizado_em = new Date().toISOString();
      }
      return {};
    }

    if (metodo === "DELETE" && caminho === "/conta") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta primeiro." });
      if ((st.sessao.autenticada_ha_segundos ?? 9999) > 600) {
        throw new ErroApi({ status: 401, codigo: "reautenticar", mensagem: "Entre novamente com o Google para apagar sua conta." });
      }
      if (st.minhaAvaliacao) st.minhaAvaliacao.estado_publicacao = "retirada";
      st.avaliacoes = st.avaliacoes.filter((a) => a.id !== st.minhaAvaliacao?.id);
      if (corpo?.apagar_mensagens) st.meusFeedbacks = [];
      st.minhaAvaliacao = null;
      st.sessao.logado = false;
      st.sessao.usuario = null;
      st.sessao.tem_avaliacao = false;
      st.sessao.autenticada_ha_segundos = null;
      return {};
    }

    if (metodo === "GET" && caminho === "/avaliacoes/minha") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta." });
      if (!st.minhaAvaliacao || ["retirada", "substituida"].includes(st.minhaAvaliacao.estado_publicacao)) {
        throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Você ainda não tem avaliação ativa." });
      }
      return structuredClone(st.minhaAvaliacao);
    }

    if (metodo === "POST" && caminho === "/avaliacoes") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com o Google para avaliar." });
      if (idempotencyKey && st.idempotencia.has(`POST /avaliacoes:${idempotencyKey}`)) {
        return st.idempotencia.get(`POST /avaliacoes:${idempotencyKey}`);
      }
      if (!corpo?.nota || corpo.nota < 1 || corpo.nota > 5) {
        throw new ErroApi({ status: 400, codigo: "nota_invalida", mensagem: "A nota precisa ser de 1 a 5.", campo: "nota" });
      }
      const errNome = validarNomePublico(corpo?.nome);
      if (errNome) throw new ErroApi({ status: 400, codigo: "nome_invalido", mensagem: errNome, campo: "nome" });
      if (corpo?.autorizo_publicar !== true) {
        throw new ErroApi({ status: 400, codigo: "valor_invalido", mensagem: "Marque a autorização de publicação.", campo: "autorizo_publicar" });
      }
      if (st.minhaAvaliacao && !["retirada", "substituida"].includes(st.minhaAvaliacao.estado_publicacao)) {
        throw new ErroApi({ status: 409, codigo: "avaliacao_existente", mensagem: "Sua conta já tem uma avaliação ativa.", dados: { id: st.minhaAvaliacao.id } });
      }
      const agora = new Date().toISOString();
      const novoId = "fb_DemoSite" + String(Date.now()).slice(-4);
      st.sessao.usuario.nome = corpo.nome.trim();
      st.minhaAvaliacao = {
        id: novoId,
        tipo: "avaliacao",
        nota: Number(corpo.nota),
        texto: String(corpo.texto || "").trim(),
        estado_publicacao: "pendente",
        motivo_publico: null,
        estado_atendimento: "recebido",
        versao_implementada: null,
        gerenciado_pela_conta: true,
        criado_em: agora,
        atualizado_em: agora,
        respostas: [],
      };
      st.meusFeedbacks.unshift(structuredClone(st.minhaAvaliacao));
      st.sessao.tem_avaliacao = true;
      const resp = { id: novoId, estado_publicacao: "pendente" };
      if (idempotencyKey) st.idempotencia.set(`POST /avaliacoes:${idempotencyKey}`, resp);
      return resp;
    }

    if (metodo === "PUT" && caminho === "/avaliacoes/minha") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta." });
      if (!st.minhaAvaliacao) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Nenhuma avaliação ativa." });
      const errNome = validarNomePublico(corpo?.nome);
      if (errNome) throw new ErroApi({ status: 400, codigo: "nome_invalido", mensagem: errNome, campo: "nome" });
      st.sessao.usuario.nome = corpo.nome.trim();
      st.minhaAvaliacao.nota = Number(corpo.nota);
      st.minhaAvaliacao.texto = String(corpo.texto || "").trim();
      st.minhaAvaliacao.estado_publicacao = "pendente";
      st.minhaAvaliacao.atualizado_em = new Date().toISOString();
      return structuredClone(st.minhaAvaliacao);
    }

    if (metodo === "DELETE" && caminho === "/avaliacoes/minha") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta." });
      if ((st.sessao.autenticada_ha_segundos ?? 9999) > 600) {
        throw new ErroApi({ status: 401, codigo: "reautenticar", mensagem: "Retirar a avaliação exige login feito nos últimos 10 minutos." });
      }
      if (!st.minhaAvaliacao) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Nenhuma avaliação ativa." });
      const id = st.minhaAvaliacao.id;
      st.minhaAvaliacao.estado_publicacao = "retirada";
      st.avaliacoes = st.avaliacoes.filter((a) => a.id !== id);
      st.sessao.tem_avaliacao = false;
      return { id, estado_publicacao: "retirada" };
    }

    if (metodo === "GET" && caminho === "/meus-feedbacks") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com sua conta." });
      const q = query || {};
      let list = [...st.meusFeedbacks];
      if (q.tipo) list = list.filter((x) => x.tipo === q.tipo);
      const pp = Math.max(1, Math.min(50, Number(q.por_pagina) || 10));
      const pg = Math.max(1, Number(q.pagina) || 1);
      return { itens: list.slice((pg - 1) * pp, pg * pp), pagina: pg, por_pagina: pp, total: list.length, paginas: Math.ceil(list.length / pp) };
    }

    if (metodo === "POST" && caminho === "/feedbacks") {
      if (corpo?._hp) throw new ErroApi({ status: 400, codigo: "valor_invalido", mensagem: "Envio recusado.", campo: "_hp" });
      if (!corpo?.tipo || !(corpo.tipo in ROTULOS_TIPO)) {
        throw new ErroApi({ status: 400, codigo: "tipo_invalido", mensagem: "Escolha um tipo válido.", campo: "tipo" });
      }
      if (corpo.tipo === "avaliacao" && (!corpo.nota || corpo.nota < 1 || corpo.nota > 5)) {
        throw new ErroApi({ status: 400, codigo: "nota_invalida", mensagem: "Escolha de 1 a 5 estrelas.", campo: "nota" });
      }
      const txt = String(corpo.texto || "").trim();
      if (corpo.tipo !== "avaliacao" && !txt) {
        throw new ErroApi({ status: 400, codigo: "texto_invalido", mensagem: "Escreva sua mensagem antes de enviar.", campo: "texto" });
      }
      if (txt.length > 1000) throw new ErroApi({ status: 400, codigo: "texto_invalido", mensagem: "Máximo de 1.000 caracteres.", campo: "texto" });
      if (corpo.quer_resposta) {
        const ct = String(corpo.contato || "").trim();
        if (ct.length < 5 || ct.length > 120) {
          throw new ErroApi({ status: 400, codigo: "contato_invalido", mensagem: "Informe um contato entre 5 e 120 caracteres.", campo: "contato" });
        }
      }
      const agora = new Date().toISOString();
      const id = "fb_Priv" + String(Date.now()).slice(-8);
      const item = {
        id,
        tipo: corpo.tipo,
        nota: corpo.nota ?? null,
        texto: txt,
        estado_publicacao: "privada",
        motivo_publico: null,
        estado_atendimento: "recebido",
        versao_implementada: null,
        gerenciado_pela_conta: Boolean(st.sessao.logado),
        criado_em: agora,
        atualizado_em: agora,
        respostas: [],
      };
      if (corpo.credencial) {
        const bytes = decodeBase64Url(corpo.credencial);
        if (!bytes || bytes.length !== 32) {
          throw new ErroApi({ status: 400, codigo: "credencial_invalida", mensagem: "Credencial inválida.", campo: "credencial" });
        }
        const comp = montarComprovante(bytes);
        st.acompanhamento.set(comp, item);
      }
      if (st.sessao.logado) st.meusFeedbacks.unshift(structuredClone(item));
      return { id, rascunho: null };
    }

    if (metodo === "POST" && caminho === "/acompanhamento/consultar") {
      const lista = corpo?.comprovantes || [];
      const itens = [];
      const naoEncontrados = [];
      lista.forEach((comp, idx) => {
        const val = validarComprovante(comp);
        if (!val.valido) throw new ErroApi({ status: 400, codigo: "comprovante_invalido", mensagem: val.motivo, campo: "comprovante" });
        const achado = st.acompanhamento.get(val.comprovante);
        if (achado) itens.push({ posicao: idx, feedback: structuredClone(achado) });
        else naoEncontrados.push(idx);
      });
      return { itens, nao_encontrados: naoEncontrados, consultado_em: new Date().toISOString(), cursor: 42 };
    }

    if (metodo === "POST" && caminho === "/acompanhamento/excluir") {
      const val = validarComprovante(corpo?.comprovante);
      if (!val.valido) throw new ErroApi({ status: 400, codigo: "comprovante_invalido", mensagem: val.motivo, campo: "comprovante" });
      const achado = st.acompanhamento.get(val.comprovante);
      if (!achado) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Envio não encontrado ou já apagado." });
      if (achado.gerenciado_pela_conta) {
        throw new ErroApi({ status: 403, codigo: "gerenciado_pela_conta", mensagem: "Este feedback pertence a uma conta: gerencie em Minha conta." });
      }
      st.acompanhamento.delete(val.comprovante);
      return {};
    }

    // Ponte app -> site (simulação fiel ao contrato F1.2 + [F4])
    if (metodo === "GET" && caminho === "/rascunhos/atual") {
      if (!st.rascunhoAtual) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Nenhum pedido de publicação aberto nesta sessão." });
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    }

    if (metodo === "POST" && (caminho === "/rascunhos/abrir" || caminho === "/rascunhos/parear")) {
      if (caminho === "/rascunhos/parear") {
        const cod = String(corpo?.codigo || "").trim().toUpperCase();
        if (cod === "USO-409") {
          throw new ErroApi({ status: 409, codigo: "rascunho_em_uso", mensagem: "Este pedido já foi aberto em outro navegador." });
        }
        if (cod === "EXP-410") {
          throw new ErroApi({ status: 410, codigo: "rascunho_expirado", mensagem: "Este pedido expirou." });
        }
        if (cod !== st.rascunhoBase.codigo) {
          throw new ErroApi({ status: 400, codigo: "codigo_invalido", mensagem: "Código não encontrado. Na simulação local use K7P-4QX.", campo: "codigo" });
        }
      }
      st.rascunhoAtual = {
        estado: "pareamento_pendente",
        versao: 1,
        codigo: st.rascunhoBase.codigo,
        numero_pareamento: st.rascunhoBase.numero_pareamento,
        nota: st.rascunhoBase.nota,
        texto: st.rascunhoBase.texto,
        nome_escolhido: null,
        vai_substituir: st.rascunhoBase.vai_substituir,
        expira_em: new Date(Date.now() + 25 * 60 * 1000).toISOString(),
      };
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    }

    if (metodo === "POST" && caminho === "/rascunhos/atual/autorizar") {
      if (!st.sessao.logado) throw new ErroApi({ status: 401, codigo: "nao_autenticado", mensagem: "Entre com o Google para autorizar." });
      if (!st.rascunhoAtual) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Pedido não encontrado." });
      if (["confirmado", "cancelado", "expirado"].includes(st.rascunhoAtual.estado)) {
        throw new ErroApi({ status: 410, codigo: "rascunho_expirado", mensagem: "Este pedido não pode mais ser alterado.", dados: snapshotRascunhoDemo(st.rascunhoAtual, st.sessao) });
      }
      if (Number(corpo?.versao) !== st.rascunhoAtual.versao || st.rascunhoAtual.estado !== "aberto") {
        throw new ErroApi({ status: 409, codigo: "estado_mudou", mensagem: "O estado mudou desde a última leitura.", dados: snapshotRascunhoDemo(st.rascunhoAtual, st.sessao) });
      }
      const errNome = validarNomePublico(corpo?.nome);
      if (errNome) throw new ErroApi({ status: 400, codigo: "nome_invalido", mensagem: errNome, campo: "nome" });
      if (corpo?.autorizo_publicar !== true) {
        throw new ErroApi({ status: 400, codigo: "valor_invalido", mensagem: "Marque a autorização para continuar.", campo: "autorizo_publicar" });
      }
      st.rascunhoAtual.estado = "autorizado_no_site";
      st.rascunhoAtual.versao += 1;
      st.rascunhoAtual.nome_escolhido = corpo.nome.trim();
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    }

    if (metodo === "POST" && caminho === "/rascunhos/atual/cancelar") {
      if (!st.rascunhoAtual) throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Pedido não encontrado." });
      if (["confirmado", "cancelado", "expirado"].includes(st.rascunhoAtual.estado)) {
        throw new ErroApi({ status: 410, codigo: "rascunho_expirado", mensagem: "Este pedido já foi encerrado.", dados: snapshotRascunhoDemo(st.rascunhoAtual, st.sessao) });
      }
      if (Number(corpo?.versao) !== st.rascunhoAtual.versao) {
        throw new ErroApi({ status: 409, codigo: "estado_mudou", mensagem: "O estado mudou.", dados: snapshotRascunhoDemo(st.rascunhoAtual, st.sessao) });
      }
      st.rascunhoAtual.estado = "cancelado";
      st.rascunhoAtual.versao += 1;
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    }

    throw new ErroApi({ status: 404, codigo: "nao_encontrado", mensagem: "Endpoint não encontrado na simulação." });
  }

  /* ---------- 5. Cliente HTTP real (/api/v2) ---------- */
  async function chamarApi(metodo, caminho, { corpo = null, idempotencyKey = null, query = null } = {}) {
    if (MODO_EXEMPLO) return executarDemo(metodo, caminho, { corpo, idempotencyKey, query });

    let url = API_BASE + caminho;
    if (query) {
      const sp = new URLSearchParams();
      for (const [k, v] of Object.entries(query)) {
        if (v !== null && v !== undefined && v !== "") sp.set(k, String(v));
      }
      const qs = sp.toString();
      if (qs) url += "?" + qs;
    }

    const headers = { Accept: "application/json" };
    if (corpo !== null) headers["Content-Type"] = "application/json";
    if (idempotencyKey) headers["Idempotency-Key"] = idempotencyKey;

    let res;
    try {
      res = await fetch(url, {
        method: metodo,
        credentials: "same-origin",
        headers,
        body: corpo !== null ? JSON.stringify(corpo) : undefined,
      });
    } catch {
      throw new ErroApi({ status: 0, codigo: "erro_rede", mensagem: "Não foi possível conectar ao servidor agora." });
    }

    const retryAfter = res.headers.get("Retry-After");
    let json = null;
    try { json = await res.json(); } catch {}

    if (!res.ok || !json || json.ok !== true) {
      throw new ErroApi({
        status: res.status,
        codigo: json?.erro?.codigo || (res.status === 404 ? "nao_encontrado" : "erro_http"),
        mensagem: json?.erro?.mensagem || "",
        campo: json?.erro?.campo || null,
        dados: json?.dados || null,
        retryAfter: retryAfter ? Number(retryAfter) : null,
      });
    }

    if (metodo === "GET" && caminho === "/sessao") {
      sessaoVistaMs = Date.now();
      csrfAtual = json.dados?.csrf || "";
    }
    return json.dados;
  }

  const api = {
    getResumo: () => chamarApi("GET", "/avaliacoes/resumo"),
    getAvaliacoes: (query) => chamarApi("GET", "/avaliacoes", { query }),
    getRegras: () => chamarApi("GET", "/regras"),
    getProvedores: () => chamarApi("GET", "/provedores"),
    getSessao: () => chamarApi("GET", "/sessao"),
    getConta: () => chamarApi("GET", "/conta"),
    putContaNome: (nome) => chamarApi("PUT", "/conta", { corpo: { csrf: csrfAtual, nome } }),
    deleteConta: (apagarMensagens) => chamarApi("DELETE", "/conta", { corpo: { csrf: csrfAtual, apagar_mensagens: Boolean(apagarMensagens) } }),
    postSair: () => chamarApi("POST", "/sair", { corpo: { csrf: csrfAtual } }),
    getMinhaAvaliacao: () => chamarApi("GET", "/avaliacoes/minha"),
    postAvaliacao: (dados, idempotencyKey) => chamarApi("POST", "/avaliacoes", {
      corpo: { csrf: csrfAtual, nota: Number(dados.nota), texto: String(dados.texto || ""), nome: String(dados.nome || ""), autorizo_publicar: Boolean(dados.autorizo_publicar) },
      idempotencyKey,
    }),
    putMinhaAvaliacao: (dados) => chamarApi("PUT", "/avaliacoes/minha", {
      corpo: { csrf: csrfAtual, nota: Number(dados.nota), texto: String(dados.texto || ""), nome: String(dados.nome || "") },
    }),
    deleteMinhaAvaliacao: () => chamarApi("DELETE", "/avaliacoes/minha", { corpo: { csrf: csrfAtual } }),
    postFeedbackPrivado: (dados, idempotencyKey) => {
      const payload = {
        tipo: dados.tipo,
        nota: dados.nota ? Number(dados.nota) : null,
        texto: String(dados.texto || ""),
        quer_resposta: Boolean(dados.quer_resposta),
        contato: dados.quer_resposta ? String(dados.contato || "") : null,
        credencial: dados.credencial || null,
        quer_publicar: false,
        _hp: String(dados._hp || ""),
      };
      if (csrfAtual) payload.csrf = csrfAtual;
      return chamarApi("POST", "/feedbacks", { corpo: payload, idempotencyKey });
    },
    getMeusFeedbacks: (query) => chamarApi("GET", "/meus-feedbacks", { query }),
    postConsultarAcompanhamento: (comprovantes) => {
      const payload = { comprovantes };
      if (csrfAtual) payload.csrf = csrfAtual;
      return chamarApi("POST", "/acompanhamento/consultar", { corpo: payload });
    },
    postExcluirAcompanhamento: (comprovante, idempotencyKey) => {
      const payload = { comprovante };
      if (csrfAtual) payload.csrf = csrfAtual;
      return chamarApi("POST", "/acompanhamento/excluir", { corpo: payload, idempotencyKey });
    },
    getRascunhoAtual: () => chamarApi("GET", "/rascunhos/atual"),
    postRascunhoAbrir: (rascunho) => chamarApi("POST", "/rascunhos/abrir", { corpo: { csrf: csrfAtual, rascunho } }),
    postRascunhoParear: (codigo) => chamarApi("POST", "/rascunhos/parear", { corpo: { csrf: csrfAtual, codigo } }),
    postRascunhoAutorizar: (versao, nome, autorizoPublicar) => chamarApi("POST", "/rascunhos/atual/autorizar", {
      corpo: { csrf: csrfAtual, versao: Number(versao), nome: String(nome || ""), autorizo_publicar: Boolean(autorizoPublicar) },
    }),
    postRascunhoCancelar: (versao) => chamarApi("POST", "/rascunhos/atual/cancelar", { corpo: { csrf: csrfAtual, versao: Number(versao) } }),
  };

  /* ---------- 6. Utilitários de navegação, login retorno, versão dinâmica e barra demo ---------- */
  function urlEntrarGoogle(voltar, reautenticar = false) {
    const permitidos = ["/avaliacoes/", "/avaliacoes/confirmar/", "/minha-conta/", "/acompanhar/"];
    const destino = permitidos.includes(voltar) ? voltar : "/avaliacoes/";
    const q = new URLSearchParams({ voltar: destino });
    if (reautenticar) q.set("reautenticar", "1");
    return `${API_BASE}/entrar/google?${q.toString()}`;
  }

  function lerRetornoLogin() {
    if (!location.hash || !location.hash.includes("login=")) return null;
    const sp = new URLSearchParams(location.hash.slice(1));
    const cod = sp.get("login");
    if (!cod) return null;
    history.replaceState(null, "", location.pathname + location.search);
    const mensagens = {
      cancelado: "Entrada com Google cancelada. Você pode tentar novamente quando quiser.",
      indisponivel: "O login com Google está temporariamente indisponível.",
      erro: "Não foi possível concluir a entrada agora. Tente novamente.",
      reautenticacao: "O Google não confirmou uma autenticação recente. Entre novamente com a mesma conta ou procure o canal de privacidade do Otimizador.",
      outra_conta: "Para confirmar esta ação, entre novamente com a mesma conta Google usada nesta sessão.",
    };
    return { codigo: cod, mensagem: mensagens[cod] || mensagens.erro };
  }

  function linkComExemplo(href) {
    if (!MODO_EXEMPLO || !href || href.startsWith("http") || href.startsWith("#")) return href;
    const [caminho, hash] = href.split("#");
    const url = new URL(caminho, location.origin);
    url.searchParams.set("exemplo", "1");
    if (CENARIO_INICIAL && CENARIO_INICIAL !== "normal") url.searchParams.set("cenario", CENARIO_INICIAL);
    return url.pathname + url.search + (hash ? "#" + hash : "");
  }

  function sincronizarLinksExemplo() {
    if (!MODO_EXEMPLO) return;
    document.querySelectorAll("a[data-preservar-exemplo]").forEach((a) => {
      const orig = a.getAttribute("href");
      if (orig) a.setAttribute("href", linkComExemplo(orig));
    });
  }

  function renderizarFaixaDemo(alvo) {
    if (!MODO_EXEMPLO || !alvo) return;
    if (alvo.querySelector(".fb-demo-aviso")) return;
    const bar = document.createElement("div");
    bar.className = "fb-demo-aviso";
    bar.setAttribute("role", "status");
    const txt = document.createElement("span");
    txt.textContent = "Modo demonstração local (?exemplo=1) — exibindo dados fictícios apenas em localhost.";
    bar.append(txt);

    const acoes = document.createElement("div");
    acoes.className = "fb-demo-cenarios";
    const cenarios = [
      ["normal", "Normal (27)"],
      ["poucas", "Poucas (3)"],
      ["vazio", "Sem avaliações"],
      ["erro", "Falha API"],
      ["sem_google", "Sem Google"],
      ["logado", "Logado"],
      ["reautenticar", "Reautenticar"],
    ];
    for (const [id, rot] of cenarios) {
      const a = document.createElement("a");
      const u = new URL(location.href);
      u.searchParams.set("exemplo", "1");
      if (id === "normal") u.searchParams.delete("cenario");
      else u.searchParams.set("cenario", id);
      a.href = u.pathname + u.search;
      a.textContent = rot;
      if ((CENARIO_INICIAL || "normal") === id) a.classList.add("ativo");
      acoes.append(a);
    }
    bar.append(acoes);
    alvo.prepend(bar);
  }

  function iniciarEstruturaSubpagina() {
    document.documentElement.classList.add("js");
    document.querySelectorAll("[data-ano]").forEach((el) => { el.textContent = String(new Date().getFullYear()); });
    document.querySelector(".voltar-topo")?.addEventListener("click", () => {
      window.scrollTo({ top: 0, behavior: REDUZIDO_MQ.matches ? "auto" : "smooth" });
    });

    const menu = document.querySelector(".menu");
    if (menu) {
      const atualizarMenu = () => menu.classList.toggle("rolou", scrollY > 24);
      addEventListener("scroll", atualizarMenu, { passive: true });
      atualizarMenu();
    }

    // Versão dinâmica (mesma regra segura da página principal: nunca exibe versão antiga estática)
    const REPO = "eduardocampusti/otimizador-vencerdigital";
    const INSTALADOR = /^Otimizador-VencerDigital-(\d+\.\d+\.\d+)\.exe$/;
    const aplicarVersao = (v) => {
      if (!v || !v.versao || !v.url) return;
      document.querySelectorAll("[data-baixar]").forEach((a) => { a.href = v.url; });
      document.querySelectorAll("[data-versao]").forEach((el) => { el.textContent = v.versao; });
      document.querySelectorAll("[data-meta-versao]").forEach((el) => { el.hidden = false; });
    };
    fetch("/versao.json", { cache: "no-store" })
      .then((r) => (r.ok ? r.json() : null))
      .then((v) => {
        if (v && v.versao && v.url) { aplicarVersao(v); return; }
        return fetch(`https://api.github.com/repos/${REPO}/releases/latest`, { headers: { Accept: "application/vnd.github+json" } })
          .then((r) => (r.ok ? r.json() : null))
          .then((rel) => {
            const asset = rel?.assets?.find((a) => INSTALADOR.test(a.name));
            if (asset) aplicarVersao({ versao: asset.name.match(INSTALADOR)[1], url: asset.browser_download_url });
          });
      })
      .catch(() => {});

    sincronizarLinksExemplo();
  }

  function avisarToast(texto) {
    const rec = document.getElementById("recado");
    if (!rec) return;
    rec.textContent = texto;
    rec.classList.add("visivel");
    clearTimeout(avisarToast._t);
    avisarToast._t = setTimeout(() => rec.classList.remove("visivel"), 3000);
  }

  // Controles exclusivos da simulação local (?exemplo=1) — nunca existem fora de localhost+?exemplo=1
  const demoControles = MODO_EXEMPLO ? {
    async simularLogin(reautenticar = false) {
      const st = await carregarDemo();
      st.sessao.logado = true;
      st.sessao.usuario = { nome: st.conta.nome || "Marina T.", provedor: "google" };
      st.sessao.autenticada_ha_segundos = 5;
      if (reautenticar) st.sessao.autenticada_ha_segundos = 2;
      return structuredClone(st.sessao);
    },
    async appAbrirPorFragmento() {
      const st = await carregarDemo();
      st.rascunhoAtual = {
        estado: "pareamento_pendente",
        versao: 1,
        codigo: st.rascunhoBase.codigo,
        numero_pareamento: st.rascunhoBase.numero_pareamento,
        nota: st.rascunhoBase.nota,
        texto: st.rascunhoBase.texto,
        nome_escolhido: null,
        vai_substituir: st.rascunhoBase.vai_substituir,
        expira_em: new Date(Date.now() + 25 * 60 * 1000).toISOString(),
      };
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    },
    async appAprovarPareamento() {
      const st = await carregarDemo();
      if (!st.rascunhoAtual) return null;
      st.rascunhoAtual.estado = "aberto";
      st.rascunhoAtual.versao += 1;
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    },
    async appRecusarPareamento() {
      const st = await carregarDemo();
      st.rascunhoAtual = null;
      return null;
    },
    async appConfirmarFinal() {
      const st = await carregarDemo();
      if (!st.rascunhoAtual || st.rascunhoAtual.estado !== "autorizado_no_site") return null;
      st.rascunhoAtual.estado = "confirmado";
      st.rascunhoAtual.versao += 1;
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    },
    async appSimularConcorrencia409() {
      const st = await carregarDemo();
      if (!st.rascunhoAtual) return null;
      // Sobe a versão no servidor sem avisar a tela atual (força 409 estado_mudou na próxima ação)
      st.rascunhoAtual.versao += 1;
      if (st.rascunhoAtual.estado === "autorizado_no_site") {
        st.rascunhoAtual.estado = "aberto";
      }
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    },
    async appExpirar() {
      const st = await carregarDemo();
      if (!st.rascunhoAtual) return null;
      st.rascunhoAtual.estado = "expirado";
      st.rascunhoAtual.versao += 1;
      return snapshotRascunhoDemo(st.rascunhoAtual, st.sessao);
    },
    async appResetar() {
      const st = await carregarDemo();
      st.rascunhoAtual = null;
    },
    async simularReautenticacaoExpirada() {
      const st = await carregarDemo();
      st.sessao.autenticada_ha_segundos = 900;
    },
  } : null;

  window.OtzFeedback = {
    MODO_EXEMPLO,
    CENARIO_INICIAL,
    REGRAS_PADRAO,
    ROTULOS_TIPO,
    ErroApi,
    api,
    demo: demoControles,
    getTempoDesdeSessaoMs: () => (sessaoVistaMs ? Date.now() - sessaoVistaMs : 99999),
    gerarCredencialEComprovante,
    montarComprovante,
    validarComprovante,
    gerarIdempotencyKey,
    formatarData,
    formatarDiaMes,
    rotuloOrigem,
    buscarMotivo,
    textoEstadoPublicacao,
    infoAtendimento,
    validarNomePublico,
    textoErroAmigavel,
    criarEstrelasLeitura,
    montarSeletorEstrelas,
    urlEntrarGoogle,
    lerRetornoLogin,
    linkComExemplo,
    sincronizarLinksExemplo,
    renderizarFaixaDemo,
    iniciarEstruturaSubpagina,
    avisarToast,
  };
})();
