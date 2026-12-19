<?php
declare(strict_types=1);
/**
 * Migração 0001: esquema do feedback.sqlite (Arquitetura 5.3 e 5.4, F1.2, com os ajustes da F2A).
 * Diferenças em relação ao texto da F1.2, registradas no relatório:
 *  - eventos SEM AUTOINCREMENT, com o contador transacional eventos_contador (ajuste 3.1 do Codex);
 *  - feedbacks.legado_chave (origem|id|criado_em) UNIQUE no lugar de legado_opiniao_id UNIQUE (ajuste 3.3);
 *  - gatilhos só VALIDAM; quem escreve é o código (assim a recuperação reproduz exatamente as escritas);
 *  - tabela pendencias (operacional, sem evento) e idempotencia.chave_versao.
 * F2B (correções da auditoria F2A; nada disto foi publicado, por isso a 0001 foi revisada em vez de ganhar
 * uma 0004 que ficaria presa atrás da espera de 7 dias da 0003):
 *  - feedbacks.mudanca (cursor confiável para consultas incrementais) e feedbacks.editada_em;
 *  - respostas.publico_id (id público rs_…);
 *  - rascunhos guardam o consentimento dado no site (versao_termo, consentido_em);
 *  - gatilhos novos: autorização vigente que sustenta avaliação ativa não pode ser apagada nem mudar de dono
 *    ou de avaliação; usuarios.publico_id imutável; checkpoint da exportação nunca volta.
 * F4 (correção 3 da auditoria F3; ainda sem nenhuma publicação, revisão 'f4-r1' — bancos 'f2b-r1' são recusados
 * pela trava de esquema, sem alteração): rascunhos guardam a versão da avaliação que seria substituída
 * (substitui_versao) e o nome público da conta no momento da autorização (nome_conta).
 */
return [
    'versao' => 1,
    'descricao' => 'Esquema inicial do feedback',
    'sql' => <<<'SQL'
CREATE TABLE esquema (versao INTEGER PRIMARY KEY, aplicada_em TEXT NOT NULL, descricao TEXT NOT NULL);
CREATE TABLE config  (chave TEXT PRIMARY KEY, valor TEXT NOT NULL);
CREATE TABLE pendencias (id INTEGER PRIMARY KEY, tipo TEXT NOT NULL, detalhe TEXT NOT NULL, criado_em TEXT NOT NULL, resolvida_em TEXT);

CREATE TABLE eventos_contador (id INTEGER PRIMARY KEY CHECK (id = 1), ultimo_seq INTEGER NOT NULL CHECK (ultimo_seq >= 0), ultimo_hash TEXT NOT NULL);
CREATE TABLE eventos (
  seq INTEGER PRIMARY KEY CHECK (seq >= 1),
  criado_em TEXT NOT NULL, tipo TEXT NOT NULL, alvo TEXT NOT NULL,
  chave_versao INTEGER NOT NULL, hash_anterior TEXT NOT NULL CHECK (length(hash_anterior) = 64),
  dados BLOB NOT NULL, hash TEXT NOT NULL CHECK (length(hash) = 64)
);
CREATE TABLE exportacao (destino TEXT PRIMARY KEY, ultimo_seq INTEGER NOT NULL, ultimo_hash TEXT NOT NULL,
  arquivo TEXT NOT NULL, sha256_arquivo TEXT NOT NULL, confirmado_em TEXT NOT NULL);
-- [F2B] correção 3: o marcador de exportação nunca volta.
CREATE TRIGGER exportacao_so_avanca BEFORE UPDATE ON exportacao
WHEN NEW.ultimo_seq < OLD.ultimo_seq BEGIN SELECT RAISE(ABORT, 'checkpoint da exportacao nao volta'); END;
-- O evento novo precisa continuar exatamente o contador.
CREATE TRIGGER eventos_seq_continua BEFORE INSERT ON eventos
WHEN NEW.seq <> (SELECT ultimo_seq + 1 FROM eventos_contador WHERE id = 1)
  OR NEW.hash_anterior <> (SELECT ultimo_hash FROM eventos_contador WHERE id = 1)
BEGIN SELECT RAISE(ABORT, 'evento fora da sequencia'); END;
CREATE TRIGGER eventos_imutaveis BEFORE UPDATE ON eventos BEGIN SELECT RAISE(ABORT, 'evento e imutavel'); END;
CREATE TRIGGER contador_so_avanca BEFORE UPDATE ON eventos_contador
WHEN NEW.ultimo_seq < OLD.ultimo_seq BEGIN SELECT RAISE(ABORT, 'contador nao volta'); END;

CREATE TABLE usuarios (
  id INTEGER PRIMARY KEY, publico_id TEXT NOT NULL UNIQUE, nome_exibicao TEXT,
  equipe INTEGER NOT NULL DEFAULT 0 CHECK (equipe IN (0,1)),
  criado_em TEXT NOT NULL, ultimo_acesso TEXT NOT NULL, excluido_em TEXT,
  CHECK (excluido_em IS NULL OR nome_exibicao IS NULL)
);
CREATE TABLE identidades (
  id INTEGER PRIMARY KEY, usuario_id INTEGER NOT NULL REFERENCES usuarios(id) ON DELETE CASCADE,
  provedor TEXT NOT NULL CHECK (provedor IN ('google','microsoft','discord')),
  emissor TEXT NOT NULL, sujeito TEXT NOT NULL, criado_em TEXT NOT NULL, UNIQUE (emissor, sujeito)
);

CREATE TABLE feedbacks (
  id INTEGER PRIMARY KEY,
  publico_id TEXT NOT NULL UNIQUE,
  tipo TEXT NOT NULL CHECK (tipo IN ('avaliacao','sugestao','problema','reclamacao','elogio')),
  origem TEXT NOT NULL CHECK (origem IN ('app_v1','app','site')),
  legado INTEGER NOT NULL DEFAULT 0 CHECK (legado IN (0,1)),
  legado_chave TEXT UNIQUE,
  legado_opiniao_id INTEGER,
  nota INTEGER CHECK (nota BETWEEN 1 AND 5),
  texto TEXT NOT NULL DEFAULT '' CHECK (length(texto) <= 1000),
  versao_app TEXT, windows TEXT CHECK (windows IN ('10','11')),
  usuario_id INTEGER REFERENCES usuarios(id) ON DELETE RESTRICT,
  quer_resposta INTEGER NOT NULL DEFAULT 0 CHECK (quer_resposta IN (0,1)),
  estado_publicacao TEXT NOT NULL DEFAULT 'privada' CHECK (estado_publicacao IN
     ('privada','pendente','publicada','publicada_sem_texto','oculta','substituida','retirada')),
  motivo_publico TEXT CHECK (motivo_publico IN
     ('spam','ofensa','dados_pessoais','ilegal','fora_do_tema','duplicada','conflito_de_interesse')),
  estado_atendimento TEXT NOT NULL DEFAULT 'recebido' CHECK (estado_atendimento IN
     ('recebido','em_analise','planejado','em_desenvolvimento','implementado','respondido','resolvido','encerrado')),
  versao_implementada TEXT,
  teste INTEGER NOT NULL DEFAULT 0 CHECK (teste IN (0,1)),
  versao INTEGER NOT NULL DEFAULT 1 CHECK (versao >= 1),
  mudanca INTEGER NOT NULL DEFAULT 0,
  editada_em TEXT,
  criado_em TEXT NOT NULL, atualizado_em TEXT NOT NULL,
  apagar_em TEXT,
  CHECK (tipo <> 'avaliacao' OR nota IS NOT NULL),
  CHECK (legado = 0 OR (origem = 'app_v1' AND estado_publicacao = 'privada' AND usuario_id IS NULL AND legado_chave IS NOT NULL)),
  CHECK (legado = 1 OR legado_chave IS NULL),
  CHECK (tipo = 'avaliacao' OR estado_publicacao = 'privada'),
  CHECK (estado_publicacao NOT IN ('pendente','publicada','publicada_sem_texto','oculta','substituida') OR usuario_id IS NOT NULL),
  CHECK ((apagar_em IS NULL) = (estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta'))),
  CHECK (estado_publicacao NOT IN ('publicada_sem_texto','oculta') OR motivo_publico IS NOT NULL)
);
CREATE INDEX fb_publicas ON feedbacks (estado_publicacao, criado_em) WHERE tipo = 'avaliacao';
CREATE INDEX fb_atendimento ON feedbacks (estado_atendimento, atualizado_em);
CREATE INDEX fb_retencao ON feedbacks (apagar_em) WHERE apagar_em IS NOT NULL;
CREATE INDEX fb_usuario ON feedbacks (usuario_id) WHERE usuario_id IS NOT NULL;
CREATE INDEX fb_mudanca ON feedbacks (mudanca);
CREATE UNIQUE INDEX uma_avaliacao_por_conta ON feedbacks (usuario_id)
  WHERE tipo = 'avaliacao' AND estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta');

CREATE TABLE credenciais (
  hash TEXT PRIMARY KEY CHECK (length(hash) = 64),
  feedback_id INTEGER NOT NULL REFERENCES feedbacks(id) ON DELETE CASCADE,
  permissao TEXT NOT NULL CHECK (permissao IN ('total','somente_leitura')),
  criada_em TEXT NOT NULL, expira_em TEXT NOT NULL, revogada_em TEXT
);
CREATE INDEX cred_feedback ON credenciais (feedback_id);
CREATE TABLE contatos (
  feedback_id INTEGER PRIMARY KEY REFERENCES feedbacks(id) ON DELETE CASCADE,
  cifrado BLOB NOT NULL, chave_versao INTEGER NOT NULL, criado_em TEXT NOT NULL, apagar_em TEXT NOT NULL
);
CREATE TABLE revisoes (
  id INTEGER PRIMARY KEY, feedback_id INTEGER NOT NULL REFERENCES feedbacks(id) ON DELETE CASCADE,
  nota INTEGER, texto TEXT NOT NULL, criada_em TEXT NOT NULL, apagar_em TEXT NOT NULL
);
CREATE TABLE respostas (
  id INTEGER PRIMARY KEY, publico_id TEXT NOT NULL UNIQUE, feedback_id INTEGER NOT NULL REFERENCES feedbacks(id) ON DELETE CASCADE,
  texto TEXT NOT NULL CHECK (length(texto) BETWEEN 1 AND 2000),
  publica INTEGER NOT NULL DEFAULT 0 CHECK (publica IN (0,1)), criada_em TEXT NOT NULL, editada_em TEXT
);
CREATE TABLE autorizacoes (
  id INTEGER PRIMARY KEY,
  feedback_id INTEGER REFERENCES feedbacks(id) ON DELETE SET NULL,
  feedback_publico_id TEXT NOT NULL, usuario_publico_id TEXT NOT NULL, versao_termo TEXT NOT NULL,
  concedida_em TEXT NOT NULL, revogada_em TEXT, apagar_em TEXT,
  CHECK (revogada_em IS NULL OR apagar_em IS NOT NULL)
);
CREATE INDEX aut_feedback ON autorizacoes (feedback_id);
CREATE TABLE historico_atendimento (
  id INTEGER PRIMARY KEY, feedback_id INTEGER NOT NULL REFERENCES feedbacks(id) ON DELETE CASCADE,
  de TEXT, para TEXT NOT NULL, nota_interna TEXT, criado_em TEXT NOT NULL
);
CREATE TABLE auditoria_admin (
  id INTEGER PRIMARY KEY, criado_em TEXT NOT NULL, acao TEXT NOT NULL, alvo TEXT, detalhe TEXT, apagar_em TEXT NOT NULL
);
CREATE TABLE idempotencia (
  chave_hash TEXT PRIMARY KEY CHECK (length(chave_hash) = 64), corpo_hash TEXT NOT NULL,
  status INTEGER NOT NULL, resposta BLOB NOT NULL, chave_versao INTEGER NOT NULL,
  criado_em TEXT NOT NULL, expira_em TEXT NOT NULL
);
CREATE TABLE rascunhos (
  id_hash TEXT PRIMARY KEY, segredo_hash TEXT NOT NULL,
  feedback_id INTEGER NOT NULL REFERENCES feedbacks(id) ON DELETE CASCADE,
  codigo TEXT NOT NULL UNIQUE, numero_pareamento TEXT, pareado_sessao_hash TEXT,
  feedback_versao INTEGER, acao TEXT CHECK (acao IN ('publicar_nova','substituir')),
  substitui_publico_id TEXT, substitui_versao INTEGER, nome_conta TEXT, resumo_confirmacao TEXT,
  estado TEXT NOT NULL CHECK (estado IN ('criado','pareamento_pendente','aberto','autorizado_no_site','confirmado','cancelado','expirado')),
  sessao_hash TEXT, usuario_id INTEGER REFERENCES usuarios(id), nome_escolhido TEXT,
  versao_termo TEXT, consentido_em TEXT,
  versao INTEGER NOT NULL DEFAULT 1, criado_em TEXT NOT NULL, expira_em TEXT NOT NULL, terminado_em TEXT
);
CREATE TABLE sessoes (
  id_hash TEXT PRIMARY KEY, usuario_id INTEGER REFERENCES usuarios(id) ON DELETE CASCADE,
  dados TEXT NOT NULL, criada_em TEXT NOT NULL, ultimo_uso TEXT NOT NULL, expira_em TEXT NOT NULL, autenticada_em TEXT
);
CREATE TABLE exclusoes (
  id INTEGER PRIMARY KEY, tipo TEXT NOT NULL CHECK (tipo IN ('feedback','conta','autorizacao','contato')),
  alvo_publico_id TEXT NOT NULL, motivo TEXT NOT NULL, pedido_em TEXT NOT NULL, aplicado_em TEXT NOT NULL, apagar_em TEXT NOT NULL
);
CREATE INDEX exc_alvo ON exclusoes (alvo_publico_id);
CREATE TABLE legado_registro (
  origem TEXT NOT NULL, legado_id INTEGER NOT NULL, legado_criado_em TEXT NOT NULL,
  estado TEXT NOT NULL CHECK (estado IN ('importado','excluido','expirado')),
  feedback_publico_id TEXT, importado_em TEXT NOT NULL, encerrado_em TEXT, manter_ate TEXT NOT NULL,
  PRIMARY KEY (origem, legado_id, legado_criado_em),
  CHECK ((estado = 'importado') = (encerrado_em IS NULL)),
  CHECK (estado = 'importado' OR feedback_publico_id IS NULL)
);
CREATE INDEX leg_id ON legado_registro (origem, legado_id);

-- ===== Gatilhos de feedbacks (só validam) =====
CREATE TRIGGER fb_nasce_privado BEFORE INSERT ON feedbacks
WHEN NEW.estado_publicacao <> 'privada' OR NEW.versao <> 1
BEGIN SELECT RAISE(ABORT, 'feedback nasce privado e na versao 1'); END;

CREATE TRIGGER fb_versao_avanca BEFORE UPDATE ON feedbacks
WHEN NEW.versao <> OLD.versao + 1
BEGIN SELECT RAISE(ABORT, 'versao precisa avancar 1'); END;

CREATE TRIGGER fb_imutaveis BEFORE UPDATE ON feedbacks
WHEN NEW.publico_id IS NOT OLD.publico_id OR NEW.tipo IS NOT OLD.tipo OR NEW.origem IS NOT OLD.origem
  OR NEW.legado IS NOT OLD.legado OR NEW.legado_chave IS NOT OLD.legado_chave OR NEW.criado_em IS NOT OLD.criado_em
BEGIN SELECT RAISE(ABORT, 'campo imutavel do feedback'); END;

CREATE TRIGGER fb_transicao BEFORE UPDATE OF estado_publicacao ON feedbacks
WHEN NEW.estado_publicacao <> OLD.estado_publicacao AND NOT (
     (OLD.estado_publicacao = 'privada'  AND NEW.estado_publicacao = 'pendente')
  OR (OLD.estado_publicacao = 'retirada' AND NEW.estado_publicacao = 'pendente')
  OR (OLD.estado_publicacao = 'pendente' AND NEW.estado_publicacao IN ('publicada','publicada_sem_texto','oculta'))
  OR (OLD.estado_publicacao IN ('publicada','publicada_sem_texto','oculta') AND NEW.estado_publicacao IN ('publicada','publicada_sem_texto','oculta','pendente'))
  OR (OLD.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta') AND NEW.estado_publicacao IN ('retirada','substituida'))
)
BEGIN SELECT RAISE(ABORT, 'transicao de publicacao proibida'); END;

-- Estado ativo e público exige autorização vigente da mesma conta (INSERT já é barrado acima; aqui o UPDATE).
CREATE TRIGGER fb_exige_autorizacao BEFORE UPDATE ON feedbacks
WHEN NEW.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta') AND NOT EXISTS (
  SELECT 1 FROM autorizacoes a JOIN usuarios u ON u.publico_id = a.usuario_publico_id
  WHERE a.feedback_id = NEW.id AND u.id = NEW.usuario_id AND a.revogada_em IS NULL)
BEGIN SELECT RAISE(ABORT, 'publicacao sem autorizacao vigente'); END;

CREATE TRIGGER fb_dono_fixo_se_ativo BEFORE UPDATE OF usuario_id ON feedbacks
WHEN OLD.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta','substituida') AND NEW.usuario_id IS NOT OLD.usuario_id
BEGIN SELECT RAISE(ABORT, 'dono nao muda com a avaliacao ativa'); END;

CREATE TRIGGER fb_saida_encerrado BEFORE UPDATE OF estado_atendimento ON feedbacks
WHEN OLD.estado_atendimento = 'encerrado' AND NEW.estado_atendimento NOT IN ('encerrado','em_analise')
BEGIN SELECT RAISE(ABORT, 'de encerrado so para em_analise'); END;

CREATE TRIGGER fb_apagar_legado BEFORE DELETE ON feedbacks
WHEN OLD.legado_chave IS NOT NULL AND NOT EXISTS (
  SELECT 1 FROM legado_registro r WHERE (r.origem || '|' || r.legado_id || '|' || r.legado_criado_em) = OLD.legado_chave
  AND r.estado IN ('excluido','expirado'))
BEGIN SELECT RAISE(ABORT, 'registre a exclusao do legado antes de apagar'); END;

-- ===== Autorizações =====
CREATE TRIGGER aut_revogar_so_retirada BEFORE UPDATE OF revogada_em ON autorizacoes
WHEN OLD.revogada_em IS NULL AND NEW.revogada_em IS NOT NULL AND EXISTS (
  SELECT 1 FROM feedbacks f WHERE f.id = NEW.feedback_id AND f.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta'))
BEGIN SELECT RAISE(ABORT, 'retire a avaliacao antes de revogar a autorizacao'); END;
CREATE TRIGGER aut_nao_desrevoga BEFORE UPDATE OF revogada_em ON autorizacoes
WHEN OLD.revogada_em IS NOT NULL AND NEW.revogada_em IS NOT OLD.revogada_em
BEGIN SELECT RAISE(ABORT, 'autorizacao revogada nao volta'); END;
-- [F2B] correção 6: nascer coerente com a avaliação e com o dono dela.
CREATE TRIGGER aut_nasce_coerente BEFORE INSERT ON autorizacoes
WHEN NOT EXISTS (SELECT 1 FROM feedbacks f JOIN usuarios u ON u.id = f.usuario_id
  WHERE f.id = NEW.feedback_id AND f.publico_id = NEW.feedback_publico_id AND u.publico_id = NEW.usuario_publico_id AND f.tipo = 'avaliacao')
  OR NEW.revogada_em IS NOT NULL
BEGIN SELECT RAISE(ABORT, 'autorizacao incoerente com a avaliacao ou o dono'); END;
-- [F2B] correção 6: identificadores da autorização não mudam (não dá para "transferir" o consentimento).
-- A única mudança aceita em feedback_id é para NULO quando a avaliação já foi apagada (ON DELETE SET NULL).
CREATE TRIGGER aut_ids_imutaveis BEFORE UPDATE ON autorizacoes
WHEN NEW.feedback_publico_id IS NOT OLD.feedback_publico_id OR NEW.usuario_publico_id IS NOT OLD.usuario_publico_id
  OR NEW.versao_termo IS NOT OLD.versao_termo OR NEW.concedida_em IS NOT OLD.concedida_em OR NEW.id IS NOT OLD.id
  OR (NEW.feedback_id IS NOT OLD.feedback_id AND NOT (NEW.feedback_id IS NULL AND NOT EXISTS (SELECT 1 FROM feedbacks WHERE id = OLD.feedback_id)))
BEGIN SELECT RAISE(ABORT, 'identificadores da autorizacao sao imutaveis'); END;
-- [F2B] correção 6: autorização vigente que sustenta avaliação ativa não pode ser apagada.
CREATE TRIGGER aut_nao_apaga_vigente BEFORE DELETE ON autorizacoes
WHEN OLD.revogada_em IS NULL AND EXISTS (SELECT 1 FROM feedbacks f WHERE f.id = OLD.feedback_id
  AND f.estado_publicacao IN ('pendente','publicada','publicada_sem_texto','oculta'))
BEGIN SELECT RAISE(ABORT, 'autorizacao vigente de avaliacao ativa nao pode ser apagada'); END;
CREATE TRIGGER usu_publico_imutavel BEFORE UPDATE OF publico_id ON usuarios
WHEN NEW.publico_id IS NOT OLD.publico_id
BEGIN SELECT RAISE(ABORT, 'publico_id do usuario e imutavel'); END;

-- ===== Respostas públicas =====
CREATE TRIGGER resp_publica_ins BEFORE INSERT ON respostas
WHEN NEW.publica = 1 AND NOT EXISTS (SELECT 1 FROM feedbacks f WHERE f.id = NEW.feedback_id AND f.tipo = 'avaliacao' AND f.estado_publicacao IN ('publicada','publicada_sem_texto'))
BEGIN SELECT RAISE(ABORT, 'resposta publica so em avaliacao no ar'); END;
CREATE TRIGGER resp_publica_upd BEFORE UPDATE ON respostas
WHEN NEW.publica = 1 AND NOT EXISTS (SELECT 1 FROM feedbacks f WHERE f.id = NEW.feedback_id AND f.tipo = 'avaliacao' AND f.estado_publicacao IN ('publicada','publicada_sem_texto'))
BEGIN SELECT RAISE(ABORT, 'resposta publica so em avaliacao no ar'); END;

-- ===== Legado =====
CREATE TRIGGER leg_nao_reabre BEFORE UPDATE OF estado ON legado_registro
WHEN OLD.estado IN ('excluido','expirado') AND NEW.estado <> OLD.estado
BEGIN SELECT RAISE(ABORT, 'registro legado encerrado nao reabre'); END;
CREATE TRIGGER leg_chave_imutavel BEFORE UPDATE ON legado_registro
WHEN NEW.origem IS NOT OLD.origem OR NEW.legado_id IS NOT OLD.legado_id OR NEW.legado_criado_em IS NOT OLD.legado_criado_em
BEGIN SELECT RAISE(ABORT, 'chave do registro legado e imutavel'); END;
SQL,
];
