-- =====================================================================
-- Ajustes de segurança da auditoria de 2026-12.
-- =====================================================================

-- Quando a pessoa aceitou o vínculo (convite). Reativar só devolve "ativo"
-- para quem já aceitou alguma vez; vínculo nunca nasce ativo sem aceite.
ALTER TABLE vinculos ADD COLUMN aceito_em DATETIME NULL AFTER status;
UPDATE vinculos SET aceito_em = COALESCE(updated_at, created_at) WHERE status IN ('ativo', 'inativo');

-- Regras de avaliação da etapa (escala, média, frequência mínima, forma,
-- conceitos) congelam enquanto algum ano NÃO encerrado tiver, numa turma da
-- etapa, nota lançada ou período fechado: mudá-las alteraria médias e
-- aprovações já fechadas sem passar pela trava de período. Anos encerrados
-- não são afetados (o histórico é uma foto em resultados_finais).
DELIMITER $$
CREATE TRIGGER trg_etapas_regras_bu BEFORE UPDATE ON etapas FOR EACH ROW
BEGIN
    IF (NEW.nota_maxima <> OLD.nota_maxima OR NEW.media_aprovacao <> OLD.media_aprovacao
        OR NEW.frequencia_minima <> OLD.frequencia_minima OR NEW.forma_avaliacao <> OLD.forma_avaliacao
        OR NOT (NEW.conceitos <=> OLD.conceitos))
       AND (EXISTS (SELECT 1 FROM turmas t JOIN anos_letivos al ON al.id = t.ano_letivo_id
                      JOIN periodos p ON p.ano_letivo_id = al.id
                     WHERE t.etapa_id = OLD.id AND al.status <> 'encerrado' AND p.fechado = 1)
            OR EXISTS (SELECT 1 FROM turmas t JOIN anos_letivos al ON al.id = t.ano_letivo_id
                      JOIN ofertas o ON o.turma_id = t.id JOIN avaliacoes a ON a.oferta_id = o.id
                      JOIN notas n ON n.avaliacao_id = a.id
                     WHERE t.etapa_id = OLD.id AND al.status <> 'encerrado'))
    THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'REGRAS_CONGELADAS: as regras de avaliação da etapa não podem mudar depois de lançadas notas ou fechado um período no ano em curso.';
    END IF;
END$$
DELIMITER ;
