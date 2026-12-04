-- =====================================================================
-- Visões: números calculados a partir de notas e frequências, num só
-- lugar. Substituem tabelas antigas preenchidas à mão (desempenho_alunos,
-- desempenho_turmas, progresso_academico, nota_media, frequencia_atual...).
--
-- Regras (vindas da ETAPA da turma):
--  * nota de cada avaliação normalizada para a escala da etapa (nota_maxima);
--  * etapa por conceito: as notas são o "valor" de cada conceito, então o
--    mesmo cálculo vale; a API converte a média de volta para conceito;
--  * etapa por parecer: sem média; aprovação só pela frequência mínima;
--  * média do período = média ponderada pelos pesos; se houver recuperação
--    no período, vale a maior entre a média e a recuperação;
--  * média final = média das médias dos períodos com nota;
--  * frequência = (horas-aula - faltas) / horas-aula; falta justificada
--    continua sendo falta (a justificativa fica registrada);
--  * situação final só existe com todos os períodos fechados ou ano encerrado.
-- =====================================================================

-- Frequência por aluno e oferta (turma + disciplina).
CREATE OR REPLACE VIEW vw_frequencia AS
SELECT f.escola_id,
       au.oferta_id,
       f.aluno_id,
       SUM(au.quantidade) AS aulas,
       SUM(CASE WHEN f.presente = 0 THEN au.quantidade ELSE 0 END) AS faltas,
       SUM(CASE WHEN f.presente = 0 AND f.justificada = 1 THEN au.quantidade ELSE 0 END) AS faltas_justificadas,
       ROUND((SUM(au.quantidade) - SUM(CASE WHEN f.presente = 0 THEN au.quantidade ELSE 0 END)) * 100 / SUM(au.quantidade), 2) AS frequencia
  FROM frequencias f
  JOIN aulas au ON au.id = f.aula_id
 GROUP BY f.escola_id, au.oferta_id, f.aluno_id;

-- Média de cada aluno em cada período de cada oferta.
CREATE OR REPLACE VIEW vw_media_periodo AS
SELECT n.escola_id,
       av.oferta_id,
       av.periodo_id,
       n.aluno_id,
       ROUND(CASE
           WHEN SUM(CASE WHEN av.tipo <> 'recuperacao' THEN av.peso END) IS NULL
               THEN MAX(CASE WHEN av.tipo = 'recuperacao' THEN n.valor / av.nota_maxima * e.nota_maxima END)
           ELSE GREATEST(
               SUM(CASE WHEN av.tipo <> 'recuperacao' THEN n.valor / av.nota_maxima * e.nota_maxima * av.peso END)
                 / SUM(CASE WHEN av.tipo <> 'recuperacao' THEN av.peso END),
               COALESCE(MAX(CASE WHEN av.tipo = 'recuperacao' THEN n.valor / av.nota_maxima * e.nota_maxima END), 0))
       END, 2) AS media
  FROM notas n
  JOIN avaliacoes av ON av.id = n.avaliacao_id
  JOIN ofertas o ON o.id = av.oferta_id
  JOIN turmas t ON t.id = o.turma_id
  JOIN etapas e ON e.id = t.etapa_id
 GROUP BY n.escola_id, av.oferta_id, av.periodo_id, n.aluno_id;

-- Média final por aluno e oferta.
CREATE OR REPLACE VIEW vw_media_final AS
SELECT escola_id, oferta_id, aluno_id,
       ROUND(AVG(media), 2) AS media_final,
       COUNT(*) AS periodos_com_nota
  FROM vw_media_periodo
 GROUP BY escola_id, oferta_id, aluno_id;

-- Ano letivo "fechado para cálculo final": encerrado ou com todos os períodos fechados.
CREATE OR REPLACE VIEW vw_ano_final AS
SELECT al.escola_id,
       al.id AS ano_letivo_id,
       (al.status = 'encerrado' OR (COUNT(p.id) > 0 AND SUM(p.fechado = 0) = 0)) AS final
  FROM anos_letivos al
  LEFT JOIN periodos p ON p.ano_letivo_id = al.id
 GROUP BY al.escola_id, al.id, al.status;

-- Boletim: uma linha por matrícula x disciplina da turma, com média, frequência e situação.
CREATE OR REPLACE VIEW vw_boletim AS
SELECT m.escola_id,
       m.id AS matricula_id,
       m.aluno_id,
       m.status AS status_matricula,
       m.turma_id,
       m.ano_letivo_id,
       o.id AS oferta_id,
       o.disciplina_id,
       d.nome AS disciplina,
       o.professor_id,
       o.carga_horaria,
       mf.media_final,
       COALESCE(fr.aulas, 0) AS aulas,
       COALESCE(fr.faltas, 0) AS faltas,
       COALESCE(fr.faltas_justificadas, 0) AS faltas_justificadas,
       fr.frequencia,
       e.id AS etapa_id,
       e.forma_avaliacao,
       e.nota_maxima,
       e.media_aprovacao,
       e.frequencia_minima,
       af.final,
       CASE
           WHEN af.final = 0 THEN 'cursando'
           WHEN fr.frequencia IS NOT NULL AND fr.frequencia < e.frequencia_minima THEN 'reprovado_frequencia'
           WHEN e.forma_avaliacao = 'parecer' THEN 'aprovado'
           WHEN mf.media_final IS NULL THEN 'sem_avaliacao'
           WHEN mf.media_final >= e.media_aprovacao THEN 'aprovado'
           ELSE 'reprovado_nota'
       END AS situacao,
       (af.final = 0 AND (
            (e.forma_avaliacao <> 'parecer' AND mf.media_final IS NOT NULL AND mf.media_final < e.media_aprovacao)
         OR (fr.frequencia IS NOT NULL AND fr.frequencia < e.frequencia_minima))) AS em_risco
  FROM matriculas m
  JOIN turmas t ON t.id = m.turma_id
  JOIN etapas e ON e.id = t.etapa_id
  JOIN ofertas o ON o.turma_id = m.turma_id
  JOIN disciplinas d ON d.id = o.disciplina_id
  JOIN vw_ano_final af ON af.ano_letivo_id = m.ano_letivo_id
  LEFT JOIN vw_media_final mf ON mf.oferta_id = o.id AND mf.aluno_id = m.aluno_id
  LEFT JOIN vw_frequencia fr ON fr.oferta_id = o.id AND fr.aluno_id = m.aluno_id;

-- Alunos com matrícula ativa abaixo da média ou da frequência mínima em alguma disciplina.
CREATE OR REPLACE VIEW vw_alunos_em_risco AS
SELECT b.escola_id, b.ano_letivo_id, b.turma_id, t.nome AS turma, b.aluno_id, a.nome,
       b.oferta_id, b.disciplina, b.forma_avaliacao, b.media_final, b.frequencia, b.media_aprovacao, b.frequencia_minima
  FROM vw_boletim b
  JOIN alunos a ON a.id = b.aluno_id
  JOIN turmas t ON t.id = b.turma_id
 WHERE b.status_matricula = 'ativa' AND b.em_risco = 1;
