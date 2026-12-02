-- =====================================================================
-- Ensino e comunicação.
-- =====================================================================

-- Atividades E materiais de apoio na mesma tabela (tipo):
--   atividade = pode receber entrega e nota; material = só conteúdo (arquivo/link).
CREATE TABLE atividades (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NOT NULL,
    tipo ENUM('atividade','material') NOT NULL DEFAULT 'atividade',
    titulo VARCHAR(150) NOT NULL,
    descricao TEXT NULL,
    link VARCHAR(500) NULL,
    arquivo_id BIGINT UNSIGNED NULL,
    prazo DATETIME NULL,
    aceita_entrega TINYINT(1) NOT NULL DEFAULT 1,
    aceita_atraso TINYINT(1) NOT NULL DEFAULT 0,
    nota_maxima DECIMAL(6,2) NULL,
    avaliacao_id BIGINT UNSIGNED NULL COMMENT 'se definida, a correção lança a nota no diário',
    criado_por BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_atividades_escola (escola_id, id),
    KEY ix_atividades_oferta (oferta_id, tipo, prazo),
    CONSTRAINT fk_atividades_oferta FOREIGN KEY (escola_id, oferta_id) REFERENCES ofertas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_atividades_avaliacao FOREIGN KEY (avaliacao_id) REFERENCES avaliacoes (id) ON DELETE SET NULL,
    CONSTRAINT fk_atividades_arquivo FOREIGN KEY (arquivo_id) REFERENCES arquivos (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE entregas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    atividade_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    texto TEXT NULL,
    arquivo_id BIGINT UNSIGNED NULL,
    entregue_em DATETIME NOT NULL,
    atrasada TINYINT(1) NOT NULL DEFAULT 0,
    nota DECIMAL(6,2) NULL,
    feedback TEXT NULL,
    corrigido_em DATETIME NULL,
    corrigido_por BIGINT UNSIGNED NULL,
    UNIQUE KEY uq_entrega (atividade_id, aluno_id),
    KEY ix_entregas_aluno (escola_id, aluno_id),
    CONSTRAINT fk_entregas_atividade FOREIGN KEY (escola_id, atividade_id) REFERENCES atividades (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_entregas_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id),
    CONSTRAINT fk_entregas_arquivo FOREIGN KEY (arquivo_id) REFERENCES arquivos (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Conteúdo publicado: comunicados, FAQ, informações da secretaria e regulamentos.
CREATE TABLE publicacoes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    categoria ENUM('comunicado','faq','secretaria','regulamento') NOT NULL DEFAULT 'comunicado',
    titulo VARCHAR(200) NOT NULL,
    corpo TEXT NOT NULL,
    publico ENUM('escola','papel','turma') NOT NULL DEFAULT 'escola',
    papel VARCHAR(20) NULL,
    turma_id BIGINT UNSIGNED NULL,
    ordem SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    publicado TINYINT(1) NOT NULL DEFAULT 1,
    autor_id BIGINT UNSIGNED NOT NULL,
    publicado_em DATETIME NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY ix_publicacoes (escola_id, categoria, publicado_em),
    CONSTRAINT fk_publicacoes_turma FOREIGN KEY (escola_id, turma_id) REFERENCES turmas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_publicacoes_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notificacoes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NOT NULL,
    tipo VARCHAR(40) NOT NULL,
    titulo VARCHAR(150) NOT NULL,
    mensagem TEXT NULL,
    referencia_tipo VARCHAR(40) NULL,
    referencia_id BIGINT UNSIGNED NULL,
    lida_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_notificacoes_usuario (escola_id, usuario_id, lida_em),
    CONSTRAINT fk_notificacoes_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_notificacoes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chat. ultima_mensagem_em é mantida por trigger em mensagens.
CREATE TABLE conversas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    tipo ENUM('direta','grupo') NOT NULL,
    titulo VARCHAR(150) NULL,
    turma_id BIGINT UNSIGNED NULL,
    chave_direta VARCHAR(50) NULL COMMENT 'menorId-maiorId: impede conversa direta duplicada',
    criado_por BIGINT UNSIGNED NOT NULL,
    ultima_mensagem_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_conversa_direta (escola_id, chave_direta),
    UNIQUE KEY uq_conversas_escola (escola_id, id),
    KEY ix_conversas_recentes (escola_id, ultima_mensagem_em),
    CONSTRAINT fk_conversas_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_conversas_turma FOREIGN KEY (turma_id) REFERENCES turmas (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE conversa_participantes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    conversa_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NOT NULL,
    ultima_lida_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uq_participante (conversa_id, usuario_id),
    KEY ix_participantes_usuario (escola_id, usuario_id),
    CONSTRAINT fk_participantes_conversa FOREIGN KEY (escola_id, conversa_id) REFERENCES conversas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_participantes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mensagens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    conversa_id BIGINT UNSIGNED NOT NULL,
    autor_id BIGINT UNSIGNED NOT NULL,
    texto TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_mensagens_conversa (conversa_id, id),
    CONSTRAINT fk_mensagens_conversa FOREIGN KEY (escola_id, conversa_id) REFERENCES conversas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_mensagens_autor FOREIGN KEY (autor_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Enquetes e pesquisas de satisfação. O questionário é um documento (JSON):
-- [{"id":1,"enunciado":"...","tipo":"unica|multipla|texto|escala","obrigatoria":true,
--   "opcoes":[{"id":1,"texto":"..."}]}]
-- (antes eram 6 tabelas em duas estruturas incompatíveis)
CREATE TABLE enquetes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    titulo VARCHAR(150) NOT NULL,
    descricao TEXT NULL,
    publico ENUM('escola','papel','turma') NOT NULL,
    papel VARCHAR(20) NULL,
    turma_id BIGINT UNSIGNED NULL,
    anonima TINYINT(1) NOT NULL DEFAULT 0,
    perguntas JSON NOT NULL,
    inicio DATETIME NOT NULL,
    fim DATETIME NULL,
    criado_por BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_enquetes_escola (escola_id, id),
    KEY ix_enquetes_inicio (escola_id, inicio),
    CONSTRAINT fk_enquetes_turma FOREIGN KEY (escola_id, turma_id) REFERENCES turmas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_enquetes_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uma resposta por pessoa (participante = HMAC do usuário, com chave única).
-- Em enquete anônima, usuario_id fica NULL e só a data é guardada.
-- respostas JSON: {"<pergunta_id>": <opcao_id> | [opcao_ids] | "texto" | 1..5}
CREATE TABLE enquete_respostas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    enquete_id BIGINT UNSIGNED NOT NULL,
    participante CHAR(64) NOT NULL,
    usuario_id BIGINT UNSIGNED NULL,
    respostas JSON NOT NULL,
    respondido_em DATE NOT NULL,
    UNIQUE KEY uq_resposta_participante (enquete_id, participante),
    CONSTRAINT fk_respostas_enquete FOREIGN KEY (escola_id, enquete_id) REFERENCES enquetes (escola_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Calendário escolar e agenda pessoal (antes: localStorage do navegador).
CREATE TABLE eventos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    titulo VARCHAR(150) NOT NULL,
    descricao TEXT NULL,
    tipo ENUM('feriado','recesso','prova','reuniao','evento','pessoal') NOT NULL DEFAULT 'evento',
    escopo ENUM('escola','turma','pessoal') NOT NULL,
    turma_id BIGINT UNSIGNED NULL,
    usuario_id BIGINT UNSIGNED NULL COMMENT 'dono do evento pessoal',
    inicio DATETIME NOT NULL,
    fim DATETIME NULL,
    dia_inteiro TINYINT(1) NOT NULL DEFAULT 0,
    criado_por BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY ix_eventos_periodo (escola_id, inicio),
    CONSTRAINT fk_eventos_turma FOREIGN KEY (escola_id, turma_id) REFERENCES turmas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_eventos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
