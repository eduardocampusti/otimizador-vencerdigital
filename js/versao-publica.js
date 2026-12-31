/* Política centralizada de distribuição pública — Otimizador VencerDigital.
 *
 * Como funciona a distribuição:
 *   1. O canal estável oficial é consultado em /releases/latest (somente
 *      publicações não-rascunho e não pré-lançamento).
 *   2. A versão comercial explicitamente aprovada pelo proprietário em
 *      POLITICA.aprovada (atualmente 2.12.3) é autorizada de forma nominal
 *      e restrita, mesmo enquanto permanecer marcada como Pre-release no GitHub.
 *      Nenhum outro pré-lançamento futuro é aceito automaticamente.
 *   3. As versões válidas são comparadas numericamente (major.minor.patch):
 *      - Se /releases/latest publicar a própria 2.12.3 como estável (Latest) ou
 *        qualquer versão estável superior (ex.: 2.12.4, 2.13.0, 3.0.0), o canal
 *        estável assume automaticamente sem alterar nenhuma página do site.
 *      - Uma resposta atrasada de versão mais antiga (ex.: 2.3.2) nunca
 *        substitui a versão aprovada mais nova.
 *   4. Toda publicação aceita passa por validação estrita de repositório oficial,
 *      tag semver, versão, diretório de release, nome do instalador (.exe),
 *      URL HTTPS exata, tamanho positivo e SHA-256 (com conferência exata da
 *      assinatura conhecida para a versão aprovada).
 *   5. Quando as APIs externas estão indisponíveis (erro de rede, timeout, 5xx
 *      ou limite de requisições), o site mantém o destino oficial pré-validado
 *      da versão aprovada sem exibir metadados incertos.
 *   6. Se a versão aprovada deixar de existir (404) ou apresentar inconsistência
 *      confirmada, o site não oferece silenciosamente um instalador incorreto:
 *      direciona para a página oficial de releases do repositório sem metadados.
 *   7. Para atualizar a política em futuras liberações especiais, basta ajustar
 *      POLITICA.aprovada neste único arquivo e atualizar o destino estático de
 *      fallback sem JS nos links data-baixar.
 */
(() => {
  "use strict";

  const REPO = "eduardocampusti/otimizador-vencerdigital";
  const BASE_RELEASES = "https://github.com/" + REPO + "/releases/";
  const BASE_API = "https://api.github.com/repos/" + REPO + "/releases/";

  const POLITICA = Object.freeze({
    repo: REPO,
    baseReleases: BASE_RELEASES,
    destinoFallbackSeguro: BASE_RELEASES + "latest",
    aprovada: Object.freeze({
      versao: "2.12.3",
      tag: "v2.12.3",
      arquivo: "Instalar-Otimizador-VencerDigital-2.12.3.exe",
      url: BASE_RELEASES + "download/v2.12.3/Instalar-Otimizador-VencerDigital-2.12.3.exe",
      pagina: BASE_RELEASES + "tag/v2.12.3",
      tamanho: 82229248,
      sha256: "82cc500925c860881baad6e9d3e98cd3ff59e2d289bacd99eb17a268adc7f631"
    })
  });

  const RE_TAG = /^v(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/;
  const RE_VERSAO = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/;
  const RE_SHA256 = /^(?:sha256:)?([a-f0-9]{64})$/i;

  function extrairSha256(valor) {
    if (typeof valor !== "string") return "";
    const m = RE_SHA256.exec(valor.trim());
    return m ? m[1].toLowerCase() : "";
  }

  function compararVersoes(a, b) {
    if (typeof a !== "string" || typeof b !== "string") return NaN;
    if (!RE_VERSAO.test(a) || !RE_VERSAO.test(b)) return NaN;
    const pa = a.split(".").map(Number);
    const pb = b.split(".").map(Number);
    for (let i = 0; i < 3; i++) {
      if (pa[i] !== pb[i]) return pa[i] > pb[i] ? 1 : -1;
    }
    return 0;
  }

  function urlDownloadValida(url, tag, nomeArquivo) {
    if (typeof url !== "string") return false;
    const esperada = BASE_RELEASES + "download/" + tag + "/" + nomeArquivo;
    if (url !== esperada) return false;
    try {
      const u = new URL(url);
      return u.protocol === "https:" &&
        u.hostname === "github.com" &&
        u.pathname === "/" + REPO + "/releases/download/" + tag + "/" + nomeArquivo &&
        u.search === "" &&
        u.hash === "";
    } catch {
      return false;
    }
  }

  function validarRelease(rel, opcoes = {}) {
    const permitirPreAprovada = Boolean(opcoes.permitirPreAprovada);
    const local = opcoes.local || null;

    if (!rel || typeof rel !== "object") return null;
    if (rel.draft !== false || typeof rel.prerelease !== "boolean" || !Array.isArray(rel.assets)) return null;

    const tag = rel.tag_name;
    if (typeof tag !== "string" || !RE_TAG.test(tag)) return null;
    const versao = tag.slice(1);

    const paginaEsperada = BASE_RELEASES + "tag/" + tag;
    if (typeof rel.html_url === "string" && rel.html_url !== paginaEsperada) return null;

    const aprovada = POLITICA.aprovada;
    const ehAprovada = versao === aprovada.versao && tag === aprovada.tag;

    if (rel.prerelease === true && !(permitirPreAprovada && ehAprovada)) {
      return null;
    }

    const nomeEsperado = "Instalar-Otimizador-VencerDigital-" + versao + ".exe";
    if (!nomeEsperado.toLowerCase().endsWith(".exe")) return null;
    const urlEsperada = BASE_RELEASES + "download/" + tag + "/" + nomeEsperado;
    if (!urlDownloadValida(urlEsperada, tag, nomeEsperado)) return null;

    const candidatos = rel.assets.filter(
      a => a && typeof a === "object" && a.name === nomeEsperado && a.browser_download_url === urlEsperada
    );
    if (candidatos.length !== 1) return null;
    const ativo = candidatos[0];

    const tamanho = Number.isSafeInteger(ativo.size) && ativo.size > 0 ? ativo.size : null;
    if (!tamanho) return null;

    const digestPresente = ativo.digest !== undefined && ativo.digest !== null && ativo.digest !== "";
    const sha256 = digestPresente ? extrairSha256(ativo.digest) : "";
    if (digestPresente && !sha256) return null;

    if (ehAprovada) {
      if (nomeEsperado !== aprovada.arquivo ||
          urlEsperada !== aprovada.url ||
          tamanho !== aprovada.tamanho ||
          sha256 !== aprovada.sha256) {
        return null;
      }
    }

    const dataMs = typeof rel.published_at === "string" ? Date.parse(rel.published_at) : NaN;
    const data = Number.isFinite(dataMs) ? new Date(dataMs).toLocaleDateString("pt-BR") : "";

    // Nunca misturar notas ou metadados de versões diferentes.
    const localConfere = Boolean(
      local &&
      local.versao === versao &&
      local.url === urlEsperada &&
      local.tamanho === tamanho &&
      sha256 &&
      extrairSha256(local.sha256) === sha256
    );
    const textoNotas = localConfere && typeof local.notas === "string" && local.notas.trim()
      ? local.notas
      : rel.body;
    const notas = typeof textoNotas === "string"
      ? textoNotas.trim().split(/\r?\n/)[0].slice(0, 220)
      : "";

    return Object.freeze({
      versao,
      tag,
      arquivo: nomeEsperado,
      url: urlEsperada,
      pagina: paginaEsperada,
      tamanho,
      data,
      sha256,
      notas,
      prerelease: rel.prerelease,
      classificacaoGithub: rel.prerelease ? "pre-lancamento" : "estavel",
      origem: rel.prerelease ? "aprovada" : "estavel"
    });
  }

  function escolherPublicacao({ estavelRes, aprovadaRes, local } = {}) {
    const aprovadaCfg = POLITICA.aprovada;
    const estavel = estavelRes?.estado === "ok"
      ? validarRelease(estavelRes.dados, { permitirPreAprovada: false, local })
      : null;
    const aprovada = aprovadaRes?.estado === "ok" &&
      aprovadaRes.dados?.tag_name === aprovadaCfg.tag
      ? validarRelease(aprovadaRes.dados, { permitirPreAprovada: true, local })
      : null;

    // 1. Se o canal estável (Latest) já igualou ou superou a versão aprovada,
    // ele prevalece automaticamente (incluindo futura promoção da versão aprovada a Latest).
    if (estavel && compararVersoes(estavel.versao, aprovadaCfg.versao) >= 0) {
      return Object.freeze({
        modo: "validada",
        publicacao: estavel,
        destinoSeguro: estavel.url
      });
    }

    // 2. Enquanto o Latest estiver abaixo da versão aprovada, a versão aprovada e validada prevalece.
    if (aprovada) {
      return Object.freeze({
        modo: "validada",
        publicacao: aprovada,
        destinoSeguro: aprovada.url
      });
    }

    // 3. Se a tag da versão aprovada desapareceu (404) ou apresentou inconsistência
    // confirmada no payload, não oferecer silenciosamente um instalador incorreto.
    const aprovadaInconsistente =
      aprovadaRes?.estado === "nao_encontrado" ||
      aprovadaRes?.estado === "ok";

    if (aprovadaInconsistente) {
      return Object.freeze({
        modo: "inconsistencia_confirmada",
        publicacao: null,
        destinoSeguro: POLITICA.destinoFallbackSeguro
      });
    }

    // 4. Serviços externos indisponíveis (erro de rede, timeout, 5xx ou rate limit):
    // manter destino oficial previamente validado da versão aprovada, sem metadados incertos.
    return Object.freeze({
      modo: "indisponivel",
      publicacao: null,
      destinoSeguro: aprovadaCfg.pagina
    });
  }

  async function lerJsonDetalhado(url) {
    const controle = new AbortController();
    const limite = setTimeout(() => controle.abort(), 5500);
    try {
      const resposta = await fetch(url, {
        signal: controle.signal,
        cache: "no-cache",
        credentials: "omit"
      });
      if (resposta.status === 404) return { estado: "nao_encontrado", status: 404, dados: null };
      if (!resposta.ok) return { estado: "indisponivel", status: resposta.status, dados: null };
      const dados = await resposta.json();
      return { estado: "ok", status: resposta.status, dados };
    } catch {
      return { estado: "indisponivel", status: 0, dados: null };
    } finally {
      clearTimeout(limite);
    }
  }

  const CHAVE_CACHE = "otz_versao_pub_v6:" + POLITICA.aprovada.versao + ":" + POLITICA.aprovada.sha256.slice(0, 12);
  const TTL_CACHE_MS = 15 * 60 * 1000;

  function invalidarCacheSessao() {
    try {
      if (typeof sessionStorage !== "undefined") sessionStorage.removeItem(CHAVE_CACHE);
    } catch {}
  }

  function validarPublicacaoEmCache(v) {
    if (!v || typeof v !== "object") return null;
    if (typeof v.versao !== "string" || typeof v.tag !== "string" || typeof v.arquivo !== "string") return null;
    if (!RE_VERSAO.test(v.versao) || !RE_TAG.test(v.tag) || v.versao !== v.tag.slice(1)) return null;

    const aprovada = POLITICA.aprovada;
    const cmp = compararVersoes(v.versao, aprovada.versao);
    if (!(cmp >= 0)) return null;

    const nomeEsperado = "Instalar-Otimizador-VencerDigital-" + v.versao + ".exe";
    if (!nomeEsperado.toLowerCase().endsWith(".exe") || v.arquivo !== nomeEsperado) return null;
    if (!urlDownloadValida(v.url, v.tag, nomeEsperado)) return null;
    if (v.pagina !== BASE_RELEASES + "tag/" + v.tag) return null;
    if (!Number.isSafeInteger(v.tamanho) || v.tamanho <= 0) return null;

    if (typeof v.sha256 !== "string") return null;
    if (v.sha256 !== "" && extrairSha256(v.sha256) !== v.sha256) return null;
    if (typeof v.data !== "string" || typeof v.notas !== "string" || v.notas.length > 220) return null;

    if (typeof v.prerelease !== "boolean") return null;
    const classificacaoEsperada = v.prerelease ? "pre-lancamento" : "estavel";
    const origemEsperada = v.prerelease ? "aprovada" : "estavel";
    if (v.classificacaoGithub !== classificacaoEsperada || v.origem !== origemEsperada) return null;

    if (cmp === 0) {
      if (v.tag !== aprovada.tag ||
          v.arquivo !== aprovada.arquivo ||
          v.url !== aprovada.url ||
          v.pagina !== aprovada.pagina ||
          v.tamanho !== aprovada.tamanho ||
          v.sha256 !== aprovada.sha256) {
        return null;
      }
    } else if (v.prerelease !== false) {
      // Versões superiores à aprovada somente são aceitas quando estáveis (nunca pré-lançamento).
      return null;
    }

    return Object.freeze({
      versao: v.versao,
      tag: v.tag,
      arquivo: v.arquivo,
      url: v.url,
      pagina: v.pagina,
      tamanho: v.tamanho,
      data: v.data,
      sha256: v.sha256,
      notas: v.notas,
      prerelease: v.prerelease,
      classificacaoGithub: v.classificacaoGithub,
      origem: v.origem
    });
  }

  function lerCacheSessao() {
    try {
      if (typeof sessionStorage === "undefined") return null;
      const bruto = sessionStorage.getItem(CHAVE_CACHE);
      if (!bruto) return null;
      const reg = JSON.parse(bruto);
      const agora = Date.now();
      if (!reg || typeof reg.ts !== "number" || !Number.isFinite(reg.ts) || agora - reg.ts > TTL_CACHE_MS || agora < reg.ts) {
        invalidarCacheSessao();
        return null;
      }
      const validada = validarPublicacaoEmCache(reg.v);
      if (!validada) {
        invalidarCacheSessao();
        return null;
      }
      return validada;
    } catch {
      invalidarCacheSessao();
      return null;
    }
  }

  function gravarCacheSessao(v) {
    try {
      if (typeof sessionStorage === "undefined") return;
      const validada = validarPublicacaoEmCache(v);
      if (!validada) return;
      sessionStorage.setItem(CHAVE_CACHE, JSON.stringify({ ts: Date.now(), v: validada }));
    } catch {}
  }

  function aplicarPublicacaoNoDom(v) {
    document.querySelectorAll("a[data-baixar]").forEach(a => { a.href = v.url; });
    document.querySelectorAll("[data-versao]").forEach(el => { el.textContent = v.versao; });
    document.querySelectorAll("[data-meta-versao]").forEach(el => { el.hidden = false; });
  }

  async function carregar() {
    if (typeof location === "undefined" || location.protocol === "file:") return null;
    const precisaNotas = Boolean(document.querySelector("[data-meta-notas]"));
    const emCache = lerCacheSessao();
    if (emCache && (!precisaNotas || emCache.notas)) {
      aplicarPublicacaoNoDom(emCache);
      return emCache;
    }
    const [estavelRes, aprovadaRes, localRes] = await Promise.all([
      lerJsonDetalhado(BASE_API + "latest"),
      lerJsonDetalhado(BASE_API + "tags/" + POLITICA.aprovada.tag),
      precisaNotas ? lerJsonDetalhado("/versao.json") : Promise.resolve({ estado: "ignorado", status: 0, dados: null })
    ]);

    const decisao = escolherPublicacao({
      estavelRes,
      aprovadaRes,
      local: localRes.estado === "ok" ? localRes.dados : null
    });

    if (decisao.modo === "validada" && decisao.publicacao) {
      const v = decisao.publicacao;
      gravarCacheSessao(v);
      aplicarPublicacaoNoDom(v);
      return v;
    }

    invalidarCacheSessao();
    document.querySelectorAll("a[data-baixar]").forEach(a => { a.href = decisao.destinoSeguro; });
    document.querySelectorAll("[data-meta-versao], [data-fecho-versao]").forEach(el => { el.hidden = true; });
    return null;
  }

  window.OtzVersaoPublicaPolitica = Object.freeze({
    politica: POLITICA,
    chaveCache: CHAVE_CACHE,
    compararVersoes,
    validarRelease,
    validarPublicacaoEmCache,
    escolherPublicacao
  });

  window.OtzVersaoPublica = carregar().catch(() => null);
})();
