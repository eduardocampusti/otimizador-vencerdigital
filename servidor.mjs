// Servidor local simples do site (sem dependências). Serve esta pasta em http://localhost:4600
import { createServer } from "node:http";
import { readFile } from "node:fs/promises";
import { extname, join, normalize } from "node:path";
import { fileURLToPath } from "node:url";

const RAIZ = fileURLToPath(new URL(".", import.meta.url));
const PORTA = 4600;
const TIPOS = {
  ".html": "text/html; charset=utf-8", ".css": "text/css; charset=utf-8",
  ".js": "text/javascript; charset=utf-8", ".mjs": "text/javascript; charset=utf-8",
  ".json": "application/json; charset=utf-8", ".svg": "image/svg+xml", ".png": "image/png",
  ".jpg": "image/jpeg", ".jpeg": "image/jpeg", ".webp": "image/webp", ".ico": "image/x-icon",
  ".woff2": "font/woff2", ".txt": "text/plain; charset=utf-8",
};

createServer(async (req, res) => {
  try {
    let caminho = decodeURIComponent(new URL(req.url, "http://localhost").pathname);
    if (caminho === "/" || caminho.endsWith("/")) caminho += "index.html";
    const arquivo = join(RAIZ, normalize(caminho).replace(/^(\.\.[/\\])+/, ""));
    const dados = await readFile(arquivo);
    res.writeHead(200, { "Content-Type": TIPOS[extname(arquivo).toLowerCase()] || "application/octet-stream", "Cache-Control": "no-cache" });
    res.end(dados);
  } catch {
    res.writeHead(404, { "Content-Type": "text/plain; charset=utf-8" });
    res.end("404 - nao encontrado");
  }
}).listen(PORTA, () => {
  console.log("\n  Site do Otimizador VencerDigital rodando em:\n");
  console.log("    http://localhost:" + PORTA + "\n");
  console.log("  Para parar: feche esta janela.\n");
});
