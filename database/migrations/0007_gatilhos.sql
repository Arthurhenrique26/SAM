-- =====================================================================
-- Triggers:
--  1. Bloqueio de período fechado (notas, avaliações, aulas e chamada)
--     direto no banco: vale até para quem mexer fora da API.
--  2. Auditoria automática de notas, frequência, matrículas e vínculos.
--     O usuário e o IP vêm das variáveis de sessão @sam_usuario_id e
--     @sam_ip, definidas pela API a cada requisição.
--  3. Chat: atualiza conversas.ultima_mensagem_em.
-- =====================================================================

DELIMITER $$

CREATE FUNCTION fn_periodo_fechado(p_periodo_id BIGINT UNSIGNED) RETURNS TINYINT
READS SQL DATA
BEGIN
    RETURN COALESCE((SELECT fechado FROM periodos WHERE id = p_periodo_id), 0);
END$$

CREATE PROCEDURE sp_exigir_periodo_aberto(p_periodo_id BIGINT UNSIGNED)
BEGIN
    IF fn_periodo_fechado(p_periodo_id) = 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'PERIODO_FECHADO: o período está fechado; notas, aulas e chamada não podem ser alterados.';
    END IF;
END$$

CREATE PROCEDURE sp_auditar(p_escola BIGINT UNSIGNED, p_acao VARCHAR(50), p_entidade VARCHAR(50), p_id BIGINT UNSIGNED, p_antes JSON, p_depois JSON)
BEGIN
    INSERT INTO audit_logs (escola_id, usuario_id, acao, entidade, entidade_id, antes, depois, ip, created_at)
    VALUES (p_escola, @sam_usuario_id, p_acao, p_entidade, p_id, p_antes, p_depois, @sam_ip, NOW());
END$$

-- ---------- Avaliações ----------
CREATE TRIGGER trg_avaliacoes_bi BEFORE INSERT ON avaliacoes FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_avaliacoes_bu BEFORE UPDATE ON avaliacoes FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_avaliacoes_bd BEFORE DELETE ON avaliacoes FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
END$$

-- ---------- Pareceres ----------
CREATE TRIGGER trg_pareceres_bi BEFORE INSERT ON pareceres FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_pareceres_bu BEFORE UPDATE ON pareceres FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_pareceres_bd BEFORE DELETE ON pareceres FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
END$$

-- ---------- Notas ----------
CREATE TRIGGER trg_notas_bi BEFORE INSERT ON notas FOR EACH ROW
BEGIN
    DECLARE v_periodo BIGINT UNSIGNED;
    DECLARE v_max DECIMAL(6,2);
    SELECT periodo_id, nota_maxima INTO v_periodo, v_max FROM avaliacoes WHERE id = NEW.avaliacao_id;
    CALL sp_exigir_periodo_aberto(v_periodo);
    IF NEW.valor > v_max THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'NOTA_ACIMA_DO_MAXIMO: a nota é maior que a nota máxima da avaliação.';
    END IF;
END$$

CREATE TRIGGER trg_notas_bu BEFORE UPDATE ON notas FOR EACH ROW
BEGIN
    DECLARE v_periodo BIGINT UNSIGNED;
    DECLARE v_max DECIMAL(6,2);
    SELECT periodo_id, nota_maxima INTO v_periodo, v_max FROM avaliacoes WHERE id = NEW.avaliacao_id;
    CALL sp_exigir_periodo_aberto(v_periodo);
    IF NEW.valor > v_max THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'NOTA_ACIMA_DO_MAXIMO: a nota é maior que a nota máxima da avaliação.';
    END IF;
END$$

CREATE TRIGGER trg_notas_bd BEFORE DELETE ON notas FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto((SELECT periodo_id FROM avaliacoes WHERE id = OLD.avaliacao_id));
END$$

CREATE TRIGGER trg_notas_ai AFTER INSERT ON notas FOR EACH ROW
BEGIN
    CALL sp_auditar(NEW.escola_id, 'lancar', 'nota', NEW.id, NULL,
        JSON_OBJECT('avaliacao_id', NEW.avaliacao_id, 'aluno_id', NEW.aluno_id, 'valor', NEW.valor));
END$$

CREATE TRIGGER trg_notas_au AFTER UPDATE ON notas FOR EACH ROW
BEGIN
    IF NOT (OLD.valor <=> NEW.valor) OR NOT (OLD.observacao <=> NEW.observacao) THEN
        CALL sp_auditar(NEW.escola_id, 'alterar', 'nota', NEW.id,
            JSON_OBJECT('avaliacao_id', OLD.avaliacao_id, 'aluno_id', OLD.aluno_id, 'valor', OLD.valor),
            JSON_OBJECT('avaliacao_id', NEW.avaliacao_id, 'aluno_id', NEW.aluno_id, 'valor', NEW.valor));
    END IF;
END$$

CREATE TRIGGER trg_notas_ad AFTER DELETE ON notas FOR EACH ROW
BEGIN
    CALL sp_auditar(OLD.escola_id, 'remover', 'nota', OLD.id,
        JSON_OBJECT('avaliacao_id', OLD.avaliacao_id, 'aluno_id', OLD.aluno_id, 'valor', OLD.valor), NULL);
END$$

-- ---------- Aulas ----------
CREATE TRIGGER trg_aulas_bi BEFORE INSERT ON aulas FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_aulas_bu BEFORE UPDATE ON aulas FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
    CALL sp_exigir_periodo_aberto(NEW.periodo_id);
END$$

CREATE TRIGGER trg_aulas_bd BEFORE DELETE ON aulas FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto(OLD.periodo_id);
END$$

-- ---------- Frequências (chamada) ----------
CREATE TRIGGER trg_frequencias_bi BEFORE INSERT ON frequencias FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto((SELECT periodo_id FROM aulas WHERE id = NEW.aula_id));
END$$

CREATE TRIGGER trg_frequencias_bu BEFORE UPDATE ON frequencias FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto((SELECT periodo_id FROM aulas WHERE id = NEW.aula_id));
END$$

CREATE TRIGGER trg_frequencias_bd BEFORE DELETE ON frequencias FOR EACH ROW
BEGIN
    CALL sp_exigir_periodo_aberto((SELECT periodo_id FROM aulas WHERE id = OLD.aula_id));
END$$

CREATE TRIGGER trg_frequencias_au AFTER UPDATE ON frequencias FOR EACH ROW
BEGIN
    IF NOT (OLD.presente <=> NEW.presente) OR NOT (OLD.justificativa <=> NEW.justificativa) THEN
        CALL sp_auditar(NEW.escola_id, 'alterar', 'frequencia', NEW.id,
            JSON_OBJECT('aula_id', OLD.aula_id, 'aluno_id', OLD.aluno_id, 'presente', OLD.presente, 'justificativa', OLD.justificativa),
            JSON_OBJECT('aula_id', NEW.aula_id, 'aluno_id', NEW.aluno_id, 'presente', NEW.presente, 'justificativa', NEW.justificativa));
    END IF;
END$$

CREATE TRIGGER trg_frequencias_ad AFTER DELETE ON frequencias FOR EACH ROW
BEGIN
    CALL sp_auditar(OLD.escola_id, 'remover', 'frequencia', OLD.id,
        JSON_OBJECT('aula_id', OLD.aula_id, 'aluno_id', OLD.aluno_id, 'presente', OLD.presente), NULL);
END$$

-- ---------- Matrículas ----------
CREATE TRIGGER trg_matriculas_ai AFTER INSERT ON matriculas FOR EACH ROW
BEGIN
    CALL sp_auditar(NEW.escola_id, 'matricular', 'matricula', NEW.id, NULL,
        JSON_OBJECT('aluno_id', NEW.aluno_id, 'turma_id', NEW.turma_id, 'ano_letivo_id', NEW.ano_letivo_id, 'status', NEW.status));
END$$

CREATE TRIGGER trg_matriculas_au AFTER UPDATE ON matriculas FOR EACH ROW
BEGIN
    IF NOT (OLD.status <=> NEW.status) OR NOT (OLD.turma_id <=> NEW.turma_id) THEN
        CALL sp_auditar(NEW.escola_id, 'alterar', 'matricula', NEW.id,
            JSON_OBJECT('status', OLD.status, 'turma_id', OLD.turma_id, 'data_fim', OLD.data_fim),
            JSON_OBJECT('status', NEW.status, 'turma_id', NEW.turma_id, 'data_fim', NEW.data_fim));
    END IF;
END$$

-- ---------- Vínculos (papel e status de acesso) ----------
CREATE TRIGGER trg_vinculos_ai AFTER INSERT ON vinculos FOR EACH ROW
BEGIN
    CALL sp_auditar(NEW.escola_id, 'vincular', 'usuario', NEW.usuario_id, NULL,
        JSON_OBJECT('papel', NEW.papel, 'status', NEW.status));
END$$

CREATE TRIGGER trg_vinculos_au AFTER UPDATE ON vinculos FOR EACH ROW
BEGIN
    IF NOT (OLD.papel <=> NEW.papel) OR NOT (OLD.status <=> NEW.status) THEN
        CALL sp_auditar(NEW.escola_id, 'alterar_vinculo', 'usuario', NEW.usuario_id,
            JSON_OBJECT('papel', OLD.papel, 'status', OLD.status),
            JSON_OBJECT('papel', NEW.papel, 'status', NEW.status));
    END IF;
END$$

-- ---------- Chat ----------
CREATE TRIGGER trg_mensagens_ai AFTER INSERT ON mensagens FOR EACH ROW
BEGIN
    UPDATE conversas SET ultima_mensagem_em = NEW.created_at WHERE id = NEW.conversa_id;
END$$

DELIMITER ;
