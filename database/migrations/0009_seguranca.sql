-- =====================================================================
-- Ajustes de segurança da auditoria de 2026-12.
-- =====================================================================

-- Quando a pessoa aceitou o vínculo (convite). Reativar só devolve "ativo"
-- para quem já aceitou alguma vez; vínculo nunca nasce ativo sem aceite.
ALTER TABLE vinculos ADD COLUMN aceito_em DATETIME NULL AFTER status;
UPDATE vinculos SET aceito_em = COALESCE(updated_at, created_at) WHERE status IN ('ativo', 'inativo');

-- Regras de avaliação (nota máxima, média, frequência mínima) congelam assim
-- que o ano tem período fechado ou nota lançada: mudá-las depois alteraria
-- médias e aprovações já fechadas, sem passar pela trava de período.
DELIMITER $$
CREATE TRIGGER trg_anos_letivos_regras_bu BEFORE UPDATE ON anos_letivos FOR EACH ROW
BEGIN
    IF (NEW.nota_maxima <> OLD.nota_maxima OR NEW.media_aprovacao <> OLD.media_aprovacao OR NEW.frequencia_minima <> OLD.frequencia_minima)
       AND (EXISTS (SELECT 1 FROM periodos WHERE ano_letivo_id = OLD.id AND fechado = 1)
            OR EXISTS (SELECT 1 FROM notas n JOIN avaliacoes a ON a.id = n.avaliacao_id JOIN periodos p ON p.id = a.periodo_id WHERE p.ano_letivo_id = OLD.id))
    THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REGRAS_CONGELADAS: as regras de avaliação não podem mudar depois de lançadas notas ou fechado um período.';
    END IF;
END$$
DELIMITER ;
