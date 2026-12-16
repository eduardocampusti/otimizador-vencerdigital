# Site do Otimizador VencerDigital

Ramo `site` do repositório `otimizador-vencerdigital`. Publicado em **https://otimizador.vencerdigital.com.br**.

## Como fica sempre atualizado

- **Deploy automático:** a Hostinger publica este ramo a cada `push`. Não é preciso subir arquivos à mão.
- **Download sempre na última versão:**
  - `versao.json` guarda a versão, o link do instalador, o tamanho, a data, o SHA-256 e as notas. O script de lançamento do app (`Installer/Publicar-Release.ps1`, no repo privado) atualiza este arquivo depois de criar cada Release. O push resultante republica o site.
  - O site também lê ao vivo o último Release do GitHub e mostra o mais novo dos dois.
  - Sem JavaScript, o botão leva a `releases/latest`, que é sempre a versão atual.

## Ver no computador

Dois cliques em `rodar-localhost.cmd` (precisa do Node.js). Abre em http://localhost:4600.

## Estrutura

- `index.html`, `estilo.css`, `app.js`: a página
- `img/telas/`: prints reais do app (WebP)
- `fontes/`: Rubik, Figtree e JetBrains Mono (licença OFL)
- `versao.json`: versão publicada (atualizada pelo lançamento)
- `.htaccess`: HTTPS, cache e proteção da pasta `.git`
