-- =====================================================================
-- Secretaria: uma tabela de solicitações para tudo que é pedido à escola.
--   documentos (declarações, histórico) -> ao deferir, gera o PDF e o código de validação
--   rematrícula                         -> ao deferir, cria a matrícula
--   suporte / outro                     -> pergunta e resposta
-- Substitui: declaracao, chamados de suporte e documentos emitidos.
-- Emissão direta pela secretaria também gera uma solicitação já deferida.
-- =====================================================================

CREATE TABLE solicitacoes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    protocolo VARCHAR(30) NOT NULL,
    tipo ENUM('declaracao_matricula','declaracao_frequencia','historico_escolar','rematricula','suporte','outro') NOT NULL,
    categoria VARCHAR(40) NULL COMMENT 'suporte: duvida, problema_tecnico, financeiro, sugestao...',
    solicitante_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NULL COMMENT 'obrigatório para documentos e rematrícula',
    ano_letivo_id BIGINT UNSIGNED NULL COMMENT 'ano de destino da rematrícula',
    assunto VARCHAR(150) NULL,
    descricao TEXT NULL,
    anexo_arquivo_id BIGINT UNSIGNED NULL,
    status ENUM('pendente','em_analise','deferida','indeferida','cancelada') NOT NULL DEFAULT 'pendente',
    resposta TEXT NULL,
    atendido_por BIGINT UNSIGNED NULL,
    atendido_em DATETIME NULL,
    -- resultado do atendimento
    matricula_id BIGINT UNSIGNED NULL,
    documento_arquivo_id BIGINT UNSIGNED NULL,
    codigo_validacao VARCHAR(20) NULL,
    hash_documento CHAR(64) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_protocolo (escola_id, protocolo),
    UNIQUE KEY uq_codigo_validacao (codigo_validacao),
    KEY ix_solicitacoes_status (escola_id, status, tipo),
    KEY ix_solicitacoes_aluno (escola_id, aluno_id),
    KEY ix_solicitacoes_solicitante (escola_id, solicitante_id),
    CONSTRAINT fk_solicitacoes_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_solicitacoes_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id),
    CONSTRAINT fk_solicitacoes_ano FOREIGN KEY (escola_id, ano_letivo_id) REFERENCES anos_letivos (escola_id, id),
    CONSTRAINT fk_solicitacoes_matricula FOREIGN KEY (escola_id, matricula_id) REFERENCES matriculas (escola_id, id),
    CONSTRAINT fk_solicitacoes_solicitante FOREIGN KEY (solicitante_id) REFERENCES usuarios (id),
    CONSTRAINT fk_solicitacoes_anexo FOREIGN KEY (anexo_arquivo_id) REFERENCES arquivos (id) ON DELETE SET NULL,
    CONSTRAINT fk_solicitacoes_documento FOREIGN KEY (documento_arquivo_id) REFERENCES arquivos (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
