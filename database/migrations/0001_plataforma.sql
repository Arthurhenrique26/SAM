-- =====================================================================
-- Plataforma: escolas (tenants), identidade, vínculos, tokens e infra.
-- Toda tabela de negócio tem escola_id e UNIQUE (escola_id, id), usado
-- pelas chaves estrangeiras compostas: o banco impede que um registro
-- aponte para dado de outra escola.
-- =====================================================================

CREATE TABLE escolas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL,
    nome VARCHAR(150) NOT NULL,
    cnpj CHAR(14) NULL,
    email VARCHAR(190) NULL,
    telefone VARCHAR(20) NULL,
    endereco VARCHAR(255) NULL,
    cidade VARCHAR(100) NULL,
    uf CHAR(2) NULL,
    plano VARCHAR(30) NOT NULL DEFAULT 'basico',
    status ENUM('ativa','suspensa','cancelada') NOT NULL DEFAULT 'ativa',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_escolas_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Identidade global: uma pessoa pode ter vínculo com mais de uma escola.
CREATE TABLE usuarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    nome VARCHAR(150) NOT NULL,
    email VARCHAR(190) NOT NULL,
    senha_hash VARCHAR(255) NULL COMMENT 'NULL até o convite ser aceito',
    telefone VARCHAR(20) NULL,
    data_nascimento DATE NULL,
    cpf_enc TEXT NULL COMMENT 'AES-256-GCM (LGPD)',
    cpf_hash CHAR(64) NULL COMMENT 'HMAC para busca e unicidade',
    foto_arquivo_id BIGINT UNSIGNED NULL,
    superadmin TINYINT(1) NOT NULL DEFAULT 0,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    preferencias JSON NULL,
    ultimo_login_em DATETIME NULL,
    senha_alterada_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_usuarios_email (email),
    UNIQUE KEY uq_usuarios_cpf (cpf_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Papel do usuário em uma escola (um vínculo por escola). Alterações são auditadas por trigger.
CREATE TABLE vinculos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NOT NULL,
    papel ENUM('diretor','coordenador','secretaria','professor','aluno','responsavel') NOT NULL,
    status ENUM('convidado','ativo','inativo') NOT NULL DEFAULT 'convidado',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vinculo (escola_id, usuario_id),
    KEY ix_vinculo_papel (escola_id, papel, status),
    KEY ix_vinculo_usuario (usuario_id, status),
    CONSTRAINT fk_vinculos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_vinculos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Todos os tokens (só o hash SHA-256 é guardado):
--   api         = sessão Bearer (expira em TOKEN_TTL_HORAS)
--   convite     = link de primeiro acesso (uso único)
--   reset_senha = link de redefinição (uso único)
CREATE TABLE tokens (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo ENUM('api','convite','reset_senha') NOT NULL,
    usuario_id BIGINT UNSIGNED NOT NULL,
    escola_id BIGINT UNSIGNED NULL COMMENT 'NULL = sessão de plataforma (superadmin) ou reset',
    token_hash CHAR(64) NOT NULL,
    ip VARCHAR(45) NULL,
    user_agent VARCHAR(255) NULL,
    expira_em DATETIME NOT NULL,
    usado_em DATETIME NULL COMMENT 'convite/reset: quando foi consumido; api: último uso',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_tokens_hash (token_hash),
    KEY ix_tokens_usuario (usuario_id, tipo),
    KEY ix_tokens_expira (expira_em),
    CONSTRAINT fk_tokens_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE,
    CONSTRAINT fk_tokens_escola FOREIGN KEY (escola_id) REFERENCES escolas (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE rate_limits (
    chave CHAR(64) NOT NULL PRIMARY KEY,
    tentativas INT UNSIGNED NOT NULL DEFAULT 0,
    expira_em DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Fila de tarefas assíncronas (e-mails). Processada por: php bin/sam worker
CREATE TABLE jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    tipo VARCHAR(50) NOT NULL,
    payload JSON NOT NULL,
    tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
    disponivel_em DATETIME NOT NULL,
    reservado_em DATETIME NULL,
    reserva VARCHAR(32) NULL,
    concluido_em DATETIME NULL,
    falhou_em DATETIME NULL,
    erro TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_jobs_pendentes (concluido_em, falhou_em, reservado_em, disponivel_em),
    KEY ix_jobs_reserva (reserva)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Trilha de auditoria. Notas, frequência, matrículas e vínculos são gravados
-- por TRIGGER (pegam qualquer alteração, inclusive SQL direto no banco).
CREATE TABLE audit_logs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NULL,
    usuario_id BIGINT UNSIGNED NULL,
    acao VARCHAR(50) NOT NULL,
    entidade VARCHAR(50) NOT NULL,
    entidade_id BIGINT UNSIGNED NULL,
    antes JSON NULL,
    depois JSON NULL,
    ip VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY ix_audit_entidade (escola_id, entidade, entidade_id),
    KEY ix_audit_usuario (escola_id, usuario_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Arquivos enviados ou gerados (fora da pasta pública).
CREATE TABLE arquivos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    uuid CHAR(36) NOT NULL,
    nome_original VARCHAR(200) NOT NULL,
    mime VARCHAR(120) NOT NULL,
    tamanho INT UNSIGNED NOT NULL,
    caminho VARCHAR(255) NOT NULL,
    contexto VARCHAR(40) NOT NULL,
    enviado_por BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_arquivos_uuid (uuid),
    UNIQUE KEY uq_arquivos_escola (escola_id, id),
    CONSTRAINT fk_arquivos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
