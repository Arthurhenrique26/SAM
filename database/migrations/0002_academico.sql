-- =====================================================================
-- Estrutura acadêmica, pessoas e matrículas.
-- =====================================================================

-- Ano letivo: calendário (períodos) e janela de rematrícula. As regras de
-- avaliação ficam na ETAPA da turma (fundamental e médio avaliam diferente).
CREATE TABLE anos_letivos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    ano SMALLINT UNSIGNED NOT NULL,
    descricao VARCHAR(100) NULL,
    inicio DATE NOT NULL,
    fim DATE NOT NULL,
    rematricula_inicio DATE NULL,
    rematricula_fim DATE NULL,
    status ENUM('planejamento','em_andamento','encerrado') NOT NULL DEFAULT 'planejamento',
    encerrado_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_ano_letivo (escola_id, ano),
    UNIQUE KEY uq_anos_escola (escola_id, id),
    CONSTRAINT ck_anos_datas CHECK (inicio < fim),
    CONSTRAINT fk_anos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Bimestres/trimestres/semestres. Período fechado: trigger bloqueia notas, aulas e chamada.
CREATE TABLE periodos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    ano_letivo_id BIGINT UNSIGNED NOT NULL,
    nome VARCHAR(60) NOT NULL,
    ordem TINYINT UNSIGNED NOT NULL,
    inicio DATE NOT NULL,
    fim DATE NOT NULL,
    fechado TINYINT(1) NOT NULL DEFAULT 0,
    fechado_em DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_periodo_ordem (ano_letivo_id, ordem),
    UNIQUE KEY uq_periodos_escola (escola_id, id),
    CONSTRAINT ck_periodos_datas CHECK (inicio <= fim),
    CONSTRAINT fk_periodos_ano FOREIGN KEY (escola_id, ano_letivo_id) REFERENCES anos_letivos (escola_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE cursos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    nome VARCHAR(150) NOT NULL,
    nivel VARCHAR(50) NULL COMMENT 'ex.: infantil, fundamental, medio, tecnico',
    descricao TEXT NULL,
    carga_horaria INT UNSIGNED NULL,
    metodologia TEXT NULL,
    objetivos TEXT NULL,
    criterios_avaliacao TEXT NULL,
    imagem_arquivo_id BIGINT UNSIGNED NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_curso_nome (escola_id, nome),
    UNIQUE KEY uq_cursos_escola (escola_id, id),
    CONSTRAINT fk_cursos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_cursos_imagem FOREIGN KEY (imagem_arquivo_id) REFERENCES arquivos (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Uma tabela só (antes: "disciplina" e "materias" duplicadas).
CREATE TABLE disciplinas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    nome VARCHAR(120) NOT NULL,
    codigo VARCHAR(20) NULL,
    carga_horaria INT UNSIGNED NULL,
    ementa TEXT NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_disciplina_nome (escola_id, nome),
    UNIQUE KEY uq_disciplinas_escola (escola_id, id),
    CONSTRAINT fk_disciplinas_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Matriz curricular: disciplinas do curso por série/módulo.
CREATE TABLE curso_disciplinas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    curso_id BIGINT UNSIGNED NOT NULL,
    disciplina_id BIGINT UNSIGNED NOT NULL,
    serie VARCHAR(30) NOT NULL DEFAULT '',
    carga_horaria INT UNSIGNED NULL,
    UNIQUE KEY uq_matriz (curso_id, disciplina_id, serie),
    CONSTRAINT fk_matriz_curso FOREIGN KEY (escola_id, curso_id) REFERENCES cursos (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_matriz_disciplina FOREIGN KEY (escola_id, disciplina_id) REFERENCES disciplinas (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Etapa de ensino e sua forma de avaliar. Uma escola pode ter infantil,
-- fundamental I e II e médio ao mesmo tempo, cada um com suas regras:
--   nota     = notas numéricas, média ponderada (fundamental II, médio)
--   conceito = o professor lança conceitos (A..E); a média é calculada pelo
--              "valor" de cada conceito e convertida de volta pelo "minimo"
--   parecer  = parecer descritivo por período, sem nota; aprovação só por
--              frequência (educação infantil, progressão continuada)
CREATE TABLE etapas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    nome VARCHAR(80) NOT NULL,
    nivel ENUM('infantil','fundamental_1','fundamental_2','medio','tecnico','outro') NOT NULL,
    forma_avaliacao ENUM('nota','conceito','parecer') NOT NULL DEFAULT 'nota',
    nota_maxima DECIMAL(6,2) NOT NULL DEFAULT 10.00,
    media_aprovacao DECIMAL(6,2) NOT NULL DEFAULT 6.00,
    frequencia_minima DECIMAL(5,2) NOT NULL DEFAULT 75.00 COMMENT 'percentual (LDB: 75; infantil: 60)',
    conceitos JSON NULL COMMENT '[{"codigo":"A","descricao":"Excelente","valor":10,"minimo":9}, ...]',
    ordem TINYINT UNSIGNED NOT NULL DEFAULT 0,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_etapa_nome (escola_id, nome),
    UNIQUE KEY uq_etapas_escola (escola_id, id),
    CONSTRAINT ck_etapas_max CHECK (nota_maxima > 0),
    CONSTRAINT ck_etapas_media CHECK (media_aprovacao <= nota_maxima),
    CONSTRAINT ck_etapas_freq CHECK (frequencia_minima BETWEEN 0 AND 100),
    CONSTRAINT ck_etapas_conceitos CHECK (forma_avaliacao <> 'conceito' OR conceitos IS NOT NULL),
    CONSTRAINT fk_etapas_escola FOREIGN KEY (escola_id) REFERENCES escolas (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Turma de um ano letivo, numa etapa. Alunos entram por matrícula (antes: turma.aluno_id).
CREATE TABLE turmas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    ano_letivo_id BIGINT UNSIGNED NOT NULL,
    etapa_id BIGINT UNSIGNED NOT NULL,
    curso_id BIGINT UNSIGNED NULL,
    nome VARCHAR(60) NOT NULL,
    serie VARCHAR(30) NULL,
    turno ENUM('manha','tarde','noite','integral') NOT NULL,
    sala VARCHAR(50) NULL,
    capacidade SMALLINT UNSIGNED NULL,
    ativo TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_turma_nome (escola_id, ano_letivo_id, nome),
    UNIQUE KEY uq_turmas_escola (escola_id, id),
    CONSTRAINT fk_turmas_ano FOREIGN KEY (escola_id, ano_letivo_id) REFERENCES anos_letivos (escola_id, id),
    CONSTRAINT fk_turmas_etapa FOREIGN KEY (escola_id, etapa_id) REFERENCES etapas (escola_id, id),
    CONSTRAINT fk_turmas_curso FOREIGN KEY (escola_id, curso_id) REFERENCES cursos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Oferta = disciplina numa turma com um professor. Base do diário.
CREATE TABLE ofertas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    turma_id BIGINT UNSIGNED NOT NULL,
    disciplina_id BIGINT UNSIGNED NOT NULL,
    professor_id BIGINT UNSIGNED NULL COMMENT 'usuarios.id',
    carga_horaria INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_oferta (turma_id, disciplina_id),
    UNIQUE KEY uq_ofertas_escola (escola_id, id),
    KEY ix_ofertas_professor (escola_id, professor_id),
    CONSTRAINT fk_ofertas_turma FOREIGN KEY (escola_id, turma_id) REFERENCES turmas (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_ofertas_disciplina FOREIGN KEY (escola_id, disciplina_id) REFERENCES disciplinas (escola_id, id),
    CONSTRAINT fk_ofertas_professor FOREIGN KEY (professor_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Grade horária por oferta (antes: cronograma global igual para todos).
CREATE TABLE horarios (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    oferta_id BIGINT UNSIGNED NOT NULL,
    dia_semana TINYINT UNSIGNED NOT NULL COMMENT '1=segunda ... 7=domingo',
    inicio TIME NOT NULL,
    fim TIME NOT NULL,
    sala VARCHAR(50) NULL,
    KEY ix_horarios_dia (escola_id, dia_semana),
    CONSTRAINT ck_horarios_dia CHECK (dia_semana BETWEEN 1 AND 7),
    CONSTRAINT ck_horarios_hora CHECK (inicio < fim),
    CONSTRAINT fk_horarios_oferta FOREIGN KEY (escola_id, oferta_id) REFERENCES ofertas (escola_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aluno: cadastro escolar. Login (usuario_id) é opcional (ex.: criança pequena).
CREATE TABLE alunos (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NULL,
    rm VARCHAR(30) NOT NULL COMMENT 'registro de matrícula; só a equipe altera',
    nome VARCHAR(150) NOT NULL,
    nome_social VARCHAR(150) NULL,
    data_nascimento DATE NULL,
    genero VARCHAR(30) NULL,
    cpf_enc TEXT NULL,
    cpf_hash CHAR(64) NULL,
    email VARCHAR(190) NULL,
    telefone VARCHAR(20) NULL,
    endereco VARCHAR(255) NULL,
    necessidades_especiais TEXT NULL,
    observacoes TEXT NULL,
    status ENUM('ativo','inativo','transferido','formado') NOT NULL DEFAULT 'ativo',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_aluno_rm (escola_id, rm),
    UNIQUE KEY uq_aluno_usuario (escola_id, usuario_id),
    UNIQUE KEY uq_aluno_cpf (escola_id, cpf_hash),
    UNIQUE KEY uq_alunos_escola (escola_id, id),
    KEY ix_alunos_nome (escola_id, nome),
    CONSTRAINT fk_alunos_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_alunos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Responsáveis e contatos de emergência (mesma pessoa, sem tabela separada).
CREATE TABLE responsaveis (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    usuario_id BIGINT UNSIGNED NULL,
    nome VARCHAR(150) NOT NULL,
    cpf_enc TEXT NULL,
    cpf_hash CHAR(64) NULL,
    email VARCHAR(190) NULL,
    telefone VARCHAR(20) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_responsavel_usuario (escola_id, usuario_id),
    UNIQUE KEY uq_responsavel_cpf (escola_id, cpf_hash),
    UNIQUE KEY uq_responsaveis_escola (escola_id, id),
    CONSTRAINT fk_responsaveis_escola FOREIGN KEY (escola_id) REFERENCES escolas (id),
    CONSTRAINT fk_responsaveis_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE aluno_responsavel (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    responsavel_id BIGINT UNSIGNED NOT NULL,
    parentesco VARCHAR(30) NOT NULL,
    financeiro TINYINT(1) NOT NULL DEFAULT 0,
    pedagogico TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'acessa boletim e frequência',
    contato_emergencia TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_aluno_responsavel (aluno_id, responsavel_id),
    CONSTRAINT fk_ar_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_ar_responsavel FOREIGN KEY (escola_id, responsavel_id) REFERENCES responsaveis (escola_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Matrícula: aluno numa turma num ano letivo.
-- "Uma matrícula ATIVA por aluno por ano" é garantida pelo banco: a coluna
-- gerada só tem valor quando status = 'ativa', e tem índice único.
CREATE TABLE matriculas (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    escola_id BIGINT UNSIGNED NOT NULL,
    aluno_id BIGINT UNSIGNED NOT NULL,
    turma_id BIGINT UNSIGNED NOT NULL,
    ano_letivo_id BIGINT UNSIGNED NOT NULL,
    status ENUM('ativa','transferida','trancada','cancelada','concluida') NOT NULL DEFAULT 'ativa',
    data_inicio DATE NOT NULL,
    data_fim DATE NULL,
    observacao VARCHAR(255) NULL,
    chave_ativa VARCHAR(45) GENERATED ALWAYS AS (IF(status = 'ativa', CONCAT(aluno_id, '-', ano_letivo_id), NULL)) STORED,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_matricula_ativa (chave_ativa),
    UNIQUE KEY uq_matriculas_escola (escola_id, id),
    KEY ix_matriculas_aluno (escola_id, aluno_id, ano_letivo_id),
    KEY ix_matriculas_turma (turma_id, status),
    CONSTRAINT fk_matriculas_aluno FOREIGN KEY (escola_id, aluno_id) REFERENCES alunos (escola_id, id),
    CONSTRAINT fk_matriculas_turma FOREIGN KEY (escola_id, turma_id) REFERENCES turmas (escola_id, id),
    CONSTRAINT fk_matriculas_ano FOREIGN KEY (escola_id, ano_letivo_id) REFERENCES anos_letivos (escola_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
