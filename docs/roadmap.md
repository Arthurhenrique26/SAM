# Roteiro do produto

Princípio: **o back faz o trabalho, o front só mostra**. Cálculos, regras, prazos, avisos e automações vivem na API, no banco e no worker. Assim o app fica simples, e o mesmo comportamento vale para web, Android e iOS.

## Fase 1: fundações (feita)
- Arquitetura multi-escola, papéis e políticas de acesso. Diário, boletim (por visões), secretaria, comunicação e enquetes.
- Nuvem: container para Cloud Run, Cloud SQL, Cloud Storage, logs no Cloud Logging e push via FCM ([deploy-gcp.md](deploy-gcp.md)).
- Segurança: auditoria completa com as correções aplicadas (abaixo) e 45 testes automatizados.

## Fase 2: ensino fundamental e médio na mesma escola (em andamento)
- **Feito:**
  - etapas de ensino com regras próprias;
  - avaliação por nota, conceito ou parecer descritivo;
  - professor polivalente;
  - histórico com conceito;
  - regras congeladas por gatilho.
- **Etapas de ensino:** educação infantil, fundamental I, fundamental II, médio e técnico. Cada uma tem sua **forma de avaliar**:
  - nota numérica, conceito (A–E ou "atingiu/não atingiu") ou parecer descritivo (comum no fundamental I);
  - regras por etapa: média, frequência, recuperação e progressão parcial.
- **BNCC:** cadastro de habilidades e competências, ligadas às aulas, atividades e avaliações (alimenta relatórios por habilidade).
- **Professor polivalente:** um mesmo professor dá várias disciplinas para a mesma turma (fundamental I).
- **Responsável como foco** no fundamental: agenda digital, ocorrências, autorizações (passeio, saída) com aceite registrado.

## Fase 3: área de estudos (aluno)
- Plano de estudos automático a partir das notas e das habilidades com dificuldade (vindas das visões).
- Banco de questões por disciplina, habilidade e dificuldade; simulados com correção automática e estatística por questão.
- Cronograma de estudos com metas, lembretes (push) e acompanhamento do tempo de estudo.
- Revisão espaçada (flashcards) gerada a partir do conteúdo das aulas.

## Fase 4: cursos da escola (LMS)
- Cursos com módulos e aulas (vídeo, texto, arquivo, quiz), publicados pela escola para alunos, comunidade ou funcionários (formação de professores).
- Matrícula livre, por convite ou paga (integração de pagamento numa fase posterior).
- Progresso por aula, certificados em PDF com o mesmo código de validação dos documentos.
- Vídeos no Cloud Storage com URL assinada de curta duração (sem link público).

## Fase 5: integração com o sistema de tarefas (estilo Slack/Trello/To-Do)
Contrato proposto, que independe da tecnologia do outro sistema:
- **Saída (webhooks):** a API publica eventos assinados (HMAC-SHA256 no cabeçalho, com reenvio e backoff pela fila). Exemplos: `atividade.criada`, `atividade.prazo_proximo`, `entrega.corrigida`, `solicitacao.criada`, `aluno.em_risco`, `comunicado.publicado`.
- **Entrada (API de integração):** tokens de integração por escola, com escopos (`tarefas:ler`, `tarefas:escrever`, ...), limite próprio e auditoria. O outro sistema cria e atualiza tarefas ligadas a uma atividade ou solicitação.
- **Identidade única:** a mesma conta entra nos dois sistemas. O SAM vira provedor OAuth2/OIDC, ou ambos usam o Firebase Auth como provedor comum.
- Mapeamento: turma ↔ canal/quadro, atividade ↔ cartão, solicitação ↔ ticket.

## Fase 6: automações (worker + Cloud Scheduler)
- Aluno em risco (nota ou frequência): avisa coordenação e responsável, com resumo semanal.
- Faltas consecutivas: alerta à secretaria no mesmo dia.
- Prazos: lembrete de atividade 24h antes; aviso ao professor sobre diário sem chamada no dia.
- Fechamento de período: aviso de notas pendentes antes do fechamento; consolidação automática.
- Rematrícula: campanha automática dentro da janela configurada, com lembretes a quem não respondeu.
- Relatórios mensais por e-mail para a direção.

## Segurança (contínuo)
Corrigido na auditoria de 2026-12:

| Achado | Correção |
|---|---|
| Uma escola podia sequestrar conta pendente e editar dados globais de usuários | Vínculo sempre por convite com aceite; dados pessoais só editáveis pela escola em conta exclusiva dela; convites isolados por escola |
| Uma escola via dados pessoais de qualquer conta da plataforma ao "vinculá-la" | Antes do aceite, a resposta é igual exista a conta ou não, e não expõe dados |
| Regras de avaliação alteráveis depois do fechamento | Gatilho `REGRAS_CONGELADAS` no banco |
| Links de convite e de senha guardados na fila e nos logs | Conteúdo apagado após o envio; produção exige SMTP; faxina automática |
| Força bruta distribuída e rajadas paralelas no login | Limite por conta (20/15 min), contagem atômica antes de conferir a senha, log de falhas |
| Professor via ex-alunos; chat com membros antigos | Acesso só a matrícula ativa (ou ano recém-encerrado); chat revalida a permissão a cada leitura e envio |
| Erro 500 com `?campo[]=`; nota sem teto; abuso de escrita | Filtros saneados; teto pela avaliação ou pelo ano; limite de escritas e uploads por usuário |
| Configuração insegura em produção | A API não sobe com debug, CORS `*`, chave inválida ou e-mail em log; HSTS, CSP e `no-store` em todas as respostas |

Próximos passos de segurança:
- 2FA (TOTP) obrigatório para direção, secretaria e superadmin.
- Cloud Armor (WAF OWASP + DDoS).
- Pentest externo antes do primeiro cliente.
- Política de retenção e exclusão de dados (LGPD), com exportação dos dados do titular.
- Varredura de dependências e da imagem no CI.
