-- =====================================================================
-- Diário de classe. Médias, frequência e situação NÃO são gravadas:
-- saem das visões (0006). Só o resultado do ano encerrado é guardado.
-- =====================================================================

CREATE TABLE aulas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    data DATE NOT NULL,
    quantidade TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'horas-aula do registro',
    conteudo TEXT NULL,
    observacao TEXT NULL,
    registrado_por BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_aulas_escola (escola_id, id),
    KEY ix_aulas_oferta (oferta_id, data),
    CONSTRAINT ck_aulas_qtd CHECK (quantidade BETWEEN 1 AND 10),
    CONSTRAINT fk_aulas_oferta FOREIGN KEY (escola_id, oferta_id) REFERENCES ofertas (escola_id, id),
    CONSTRAINT fk_aulas_periodo FOREIGN KEY (escola_id, periodo_id) REFERENCES periodos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Chamada: uma linha por aluno por aula (chave única: corrigir não duplica).
CREATE TABLE frequencias (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    aula_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    presente TINYINT(1) NOT NULL,
    justificada TINYINT(1) NOT NULL DEFAULT 0,
    justificativa VARCHAR(255) NULL,
    UNIQUE KEY uq_frequencia (aula_id, aluno_id),
    KEY ix_frequencias_aluno (escola_id, aluno_id),
    CONSTRAINT fk_frequencias_aula FOREIGN KEY (escola_id, aula_id) REFERENCES aulas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_frequencias_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Avaliações configuráveis (antes: colunas fixas nota1/nota2).
CREATE TABLE avaliacoes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    titulo VARCHAR(150) NOT NULL,
    tipo ENUM('prova','trabalho','atividade','participacao','recuperacao') NOT NULL DEFAULT 'prova',
    peso DECIMAL(5,2) NOT NULL DEFAULT 1.00,
    nota_maxima DECIMAL(6,2) NOT NULL DEFAULT 10.00,
    data DATE NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_avaliacoes_escola (escola_id, id),
    KEY ix_avaliacoes_oferta (oferta_id, periodo_id),
    CONSTRAINT ck_avaliacoes_peso CHECK (peso > 0),
    CONSTRAINT ck_avaliacoes_max CHECK (nota_maxima > 0),
    CONSTRAINT fk_avaliacoes_oferta FOREIGN KEY (escola_id, oferta_id) REFERENCES ofertas (escola_id, id),
    CONSTRAINT fk_avaliacoes_periodo FOREIGN KEY (escola_id, periodo_id) REFERENCES periodos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    avaliacao_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    valor DECIMAL(6,2) NOT NULL,
    conceito VARCHAR(5) NULL COMMENT 'etapa por conceito: o que o professor lançou (valor = valor do conceito)',
    observacao VARCHAR(255) NULL,
    lancado_por BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_nota (avaliacao_id, aluno_id),
    KEY ix_notas_aluno (escola_id, aluno_id),
    CONSTRAINT ck_notas_valor CHECK (valor >= 0),
    CONSTRAINT fk_notas_avaliacao FOREIGN KEY (escola_id, avaliacao_id) REFERENCES avaliacoes (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_notas_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Histórico oficial: foto do boletim no encerramento do ano. Fica gravado
-- (e não calculado) porque não pode mudar se as regras mudarem depois.
CREATE TABLE resultados_finais (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    matricula_id BIGINT UNSIGNED NOT NULL,
    ano_letivo_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NOT NULL,
    ano SMALLINT UNSIGNED NOT NULL,
    turma_nome VARCHAR(60) NOT NULL,
    disciplina_nome VARCHAR(120) NOT NULL,
    forma_avaliacao ENUM('nota','conceito','parecer') NOT NULL DEFAULT 'nota',
    media_final DECIMAL(6,2) NULL,
    conceito_final VARCHAR(5) NULL,
    frequencia DECIMAL(5,2) NULL,
    carga_horaria INT UNSIGNED NULL,
    situacao ENUM('aprovado','reprovado_nota','reprovado_frequencia','sem_avaliacao') NOT NULL,
    consolidado_em DATETIME NOT NULL,
    UNIQUE KEY uq_resultado (matricula_id, oferta_id),
    KEY ix_resultados_aluno (escola_id, aluno_id),
    CONSTRAINT fk_resultados_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id),
    CONSTRAINT fk_resultados_matricula FOREIGN KEY (escola_id, matricula_id) REFERENCES matriculas (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Parecer descritivo (etapas com forma "parecer", e complemento opcional nas
-- demais): por matrícula e período; oferta_id NULL = parecer geral da turma.
CREATE TABLE pareceres (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    matricula_id BIGINT UNSIGNED NOT NULL,
    periodo_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NULL,
    texto TEXT NOT NULL,
    autor_id BIGINT UNSIGNED NOT NULL,
    chave VARCHAR(70) GENERATED ALWAYS AS (CONCAT(matricula_id, '-', periodo_id, '-', COALESCE(oferta_id, 0))) STORED,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_parecer (chave),
    KEY ix_pareceres_matricula (escola_id, matricula_id),
    CONSTRAINT fk_pareceres_matricula FOREIGN KEY (escola_id, matricula_id) REFERENCES matriculas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_pareceres_periodo FOREIGN KEY (escola_id, periodo_id) REFERENCES periodos (escola_id, id),
    CONSTRAINT fk_pareceres_oferta FOREIGN KEY (escola_id, oferta_id) REFERENCES ofertas (escola_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
