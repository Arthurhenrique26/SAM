# SAM — Relatório de análise do back-end e plano para SaaS escolar multi-tenant

> Data da análise: 02/12/2026 · Commit analisado: `a143587` (branch `main`)
> Escopo: todo o código PHP (`php/`, lógica PHP embutida em `pages/`), o schema (`php/global/conexao.php` e `sql/sam.sql`), o Composer e os pontos em que o front chama o servidor.

---

## 1. Resumo executivo

O SAM é um **TCC em PHP procedural puro + MySQLi**, sem framework, sem roteador, sem camada de API. São cerca de **4.200 linhas em `php/`** mais lógica de banco espalhada em ~100 páginas de `pages/`, que misturam HTML, SQL e regra de negócio no mesmo arquivo.

O sistema tem **4 perfis**: aluno, professor, coordenador e diretor. As páginas de coordenador são cópias quase idênticas das de diretor.

**Situação real das funcionalidades:**

| Situação | Qtde aprox. | Significado |
|---|---|---|
| ✅ Funciona | ~8 | Login, logout, home do aluno, histórico do aluno, contadores do dashboard do diretor, upload de foto do aluno, leitura de notificações, leitura de informações da secretaria |
| 🟡 Parcial | ~8 | Funciona com bugs de lógica ou dados errados |
| 🔴 Quebrado | ~20 | O código existe, mas falha: tabela ou coluna inexistente, variável indefinida, nome de banco errado |
| ⚪ Só front | ~15 | Tela pronta, sem nenhum back-end (dados fixos no JS ou formulário apontando para arquivo que não existe) |

**Conclusão:** o projeto vale muito como **especificação funcional** (mapeia bem o que uma escola precisa), mas o código atual **não tem como evoluir para um produto profissional**. Não há autenticação por endpoint, autorização por papel, isolamento de dados nem consistência de schema. A recomendação é **reescrever o back-end como uma API**, usando este relatório e as telas atuais como requisito, e não tentar refatorar o código existente.

---

## 2. ⚠️ Ações urgentes (fazer antes de qualquer outra coisa)

1. **Senha real de Gmail commitada.** `php/aluno/envioEmail.php` (linhas ~31-32) contém e-mail e senha SMTP em texto puro. **Troque essa senha agora** e ative senha de app/2FA. Ela continua no histórico do git mesmo que o arquivo seja apagado. Se o repositório for público, considere a senha comprometida.
2. **Dados pessoais no repositório.** `sql/sam.sql` e `sam.session.sql` trazem nomes, e-mails, telefones e hashes de senha reais. `assets/atividades/` traz um currículo pessoal (.docx) e `assets/img/uploads/` e `uploads/` trazem fotos de usuários. Remova e, se o repo for público, limpe o histórico (`git filter-repo`).
3. **Escalonamento de privilégio no cadastro público.** `php/login/processamento.php` deixa qualquer visitante se cadastrar escolhendo o próprio cargo, inclusive **Diretor**.

---

## 3. Arquitetura atual (como está)

```
index.html                 → form de login → php/login/validar.php
pages/<perfil>/*.php       → telas (HTML + SQL + regra de negócio misturados)
php/<perfil>/*.php         → scripts que recebem POST e respondem com <script>alert()</script>
php/global/*.php           → "compartilhados": conexão, cabeçalho, chat, upload, notificações
sql/sam.sql                → dump do phpMyAdmin (schema + dados)
php/global/conexao.php     → recria banco/tabelas/FKs a cada include
```

**Problemas estruturais:**

- **Conexão duplicada em ~45 arquivos**, todos com `root` sem senha e o nome do banco escrito de jeitos diferentes: `SAM`, `sam`, `samm`, `enquetes`. Em Linux o nome é *case-sensitive*, então metade quebraria em produção. `progresso.php` usa até o usuário `'username'`.
- **`conexao.php` executa DDL em toda requisição**: `CREATE DATABASE`, ~45 `CREATE TABLE` e ~70 `ALTER TABLE ADD CONSTRAINT`, e faz `echo` do resultado. Isso polui toda resposta, quebra `header()` e JSON, e deixa cada request lento.
- **Dois schemas divergentes**: o de `conexao.php` e o de `sql/sam.sql` não batem (ex.: `enquetes`, `opcoes`, `eventos`). O código consulta colunas que não existem em nenhum dos dois.
- **Sem API**: as respostas são `echo "<script>alert('...'); window.location.href='...'</script>"`. Nenhum cliente (app mobile, SPA) consegue consumir isso.
- **`validar.php` incluído em ~80 páginas como se fosse guarda de autenticação.** Ele só age em `POST`, então **não protege nada**. Pior: qualquer formulário `action=""` nessas páginas (14 formulários) cai no `validar.php`, recebe "insira um email válido" e é mandado para o login. Por isso "criar enquete" e "adicionar informações" nunca funcionam.
- **Composer**: declara só `setasign/fpdf`, mas o código usa **PHPMailer**, que não está instalado. Todo envio de e-mail dá *fatal error*.

---

## 4. Mapa de funcionalidades — o que existe e o estado da lógica

Legenda: ✅ funciona · 🟡 parcial · 🔴 quebrado · ⚪ só front (sem back-end)

### 4.1 Autenticação e conta

| Funcionalidade | Arquivo(s) | Estado | Análise da lógica |
|---|---|---|---|
| Login | `php/login/validar.php` | 🟡 | Usa `password_verify` e `session_regenerate_id` (correto). Mas compara `$cargo == 2` com um **enum string** (`'professor'`), então telefone, CPF, endereço e gênero ficam `null` na sessão. `$roleMap[$cargo]` gera *warning*. O redirecionamento funciona por acaso, porque usa a string do enum. Não tem limite de tentativas nem proteção contra força bruta. |
| Cadastro | `php/login/processamento.php` | 🔴 | É público e o usuário escolhe o cargo. O formulário envia 1-4 e o valor é gravado como **índice do enum** (`aluno, professor, diretor, coordenador`), então **"Coordenador" (3) vira diretor e "Diretor" (4) vira coordenador**. `data_nascimento` e `genero` são `NOT NULL` sem default, o que faz o insert falhar em modo SQL estrito. |
| Esqueci a senha | `php/login/recuperarSenha.php` | 🔴 | `$tables` nunca é definida, então o `foreach` não roda e a função nunca funciona. Usa `mail()` sem configuração e link fixo em `localhost`. O JS de retorno tem erro de sintaxe (`alert(...).window`), e a mensagem de "link inválido" sai sempre, inclusive depois de um reset bem-sucedido. |
| Logout | `php/login/logout.php` | ✅ | OK. |
| Foto de perfil (aluno) | `php/global/upload.php` | ✅/🟡 | Valida MIME. Grava com nome original numa pasta pública, com permissão `0777`. |
| Editar dados pessoais (aluno) | `php/global/upload.php` | 🟡 | Lê `$_SESSION['user']['cargo']`, chave que não existe (a chave é `role`). **O próprio aluno pode alterar o próprio RM.** A coluna `curso` não existe em `usuarios`. |
| Trocar senha (aluno) | `php/global/upload.php` | ✅ | Confere a senha atual e grava o hash. Não exige política de senha forte. |
| Configurações do professor (foto/dados/senha) | `php/professor/upload.php` | 🔴 | Um bloco de "preferências" roda em **todo POST** e usa `$mysqli` e `$userId` indefinidos, o que gera *fatal error* antes de qualquer outra coisa. A troca de senha grava em `professor.senha`, coluna que não existe. |
| Configurações do diretor/coordenador | `php/diretor/config.php`, `php/coordenador/config.php` (cópias) | 🔴 | **O usuário pode trocar o próprio cargo** via POST (`cargo`), e a senha é obrigatória para salvar qualquer coisa. O `UPDATE sistema` não tem `WHERE` e não existe linha inserida. O `UPDATE notificacoes SET canais...` sem `WHERE` sobrescreve **todas** as notificações de todos os usuários. |

### 4.2 Aluno

| Funcionalidade | Arquivo(s) | Estado | Análise da lógica |
|---|---|---|---|
| Home (dashboard) | `php/aluno/home.php` | ✅ | Calcula média, maior e menor nota, tarefas pendentes, horários, últimas atualizações e eventos pessoais (cria e lista). É o **único lugar do sistema que confere o papel** do usuário (`cargo === 'aluno'`). |
| Boletim | `php/aluno/boletim.php` | 🟡 | `$id` vem implícito da página que inclui o arquivo. `$_SESSION['curso_id']` e `turma_id` nunca são definidos, então curso e turma ficam `null`. A aprovação usa **média ≥ 5 fixa no código**, enquanto `professor/historico.php` usa **≥ 7** e `sistema.nota_minima` é ignorada. Lista **todos** os módulos do banco, não os do aluno. |
| Frequência | `php/aluno/frequencia.php`, `pages/aluno/frequencia.php` | 🔴 | Consulta `d.nome`, `f.frequencia` e `f.modulo` (não existem) e a tabela `aula` (não existe). Tem SQL concatenado. |
| Histórico escolar | `php/aluno/historico.php` | ✅/🟡 | Funciona com filtros por semestre e status (prepared statements). Mostra `disciplina_id` em vez do nome. O "prazo de conclusão" é um chute (≤3 pendentes → este ano). |
| Matérias / Aulas | `php/aluno/aulas.php` | 🟡 | Atividades, pendentes e feedbacks são buscados com o **ID da matéria passado como `aluno_id`**, então os dados saem errados. Materiais e tutores estão corretos. |
| Atividade (detalhe) | `php/aluno/atividade.php` | 🟡 | Busca qualquer atividade por `?atividade_id=` **sem checar se pertence ao aluno** (IDOR). |
| Solicitar declaração | `php/aluno/documentos.php` | 🔴 | O insert não envia `usuario_id` e `turma_id` (`NOT NULL` + FK), então falha. No `conexao.php`, a tabela `declaracao` tem a coluna `tipo_declaracao` **duplicada** e nem chega a ser criada. |
| Rematrícula | `php/aluno/documentos.php` | 🟡 | O prazo está fixo no código (`2024-10-09` a `2024-12-16`), então hoje sempre responde "fora do prazo". Usa a **matrícula enviada pelo formulário** como `aluno_id` em vez de pegar da sessão. |
| Suporte por e-mail | `php/aluno/envioEmail.php` | 🔴 | PHPMailer não está instalado. As credenciais estão no código. `setFrom` com o e-mail do aluno seria rejeitado pelo Gmail (SPF/DMARC). |
| Suporte (formulário) | `php/global/envioSuporte.php` | 🔴/⚠️ | Não exige login. **Upload sem validação de tipo, com nome original, numa pasta servida pelo Apache**: dá para enviar um `.php` e executar código no servidor (RCE). |
| Chat | `php/global/chat.php` | 🟡 | Envia e lista mensagens privadas. O insert omite `chat_turma` (`NOT NULL` + FK). A consulta de contatos recentes usa `ORDER BY MAX()` sem `GROUP BY`, o que dá erro no MySQL 8. `FILTER_SANITIZE_STRING` é obsoleto no PHP 8.1+. Funciona por *polling*. |
| Enquetes (responder) | `pages/aluno/enquete.php` | ⚪ | Os formulários estão vazios e não há endpoint (`php/global/enquetes.php` tem **0 linhas**). |
| Notificações (ler) | `php/global/notificacao.php` | ✅ | Lista as notificações do usuário. Não há endpoint para marcar como lida. |
| Secretaria / FAQ / calendário | `pages/aluno/secretaria.php`, `php/global/cronograma.php` | ✅/🟡 | Lê `secretaria` por tipo. O cronograma é **global**: todos os alunos veem a mesma grade, sem filtro por turma. |
| Perfil | `php/aluno/perfil.php` | 🟡 | Lê `atividade_extracurricular` filtrando por `professor_id` e uma coluna `atividade` que não existe. Busca o contato de emergência pelo `id` do contato em vez do `aluno_id`. |
| Feedback / FAQ | `pages/aluno/feedback.php`, `faq.php` | ⚪ | Só front. |

### 4.3 Professor

| Funcionalidade | Arquivo(s) | Estado | Análise da lógica |
|---|---|---|---|
| Home | `php/professor/home.php` | ✅/🟡 | Tarefas, atualizações e horário funcionam. "Chamadas pendentes" usa `frequencia.status='pendente'`, um conceito que não existe no fluxo. |
| Chamada (frequência) | `php/professor/chamada.php` | 🔴/⚠️ | **SQL injection** (`turma` e `materia` do GET concatenados). A lógica do filtro está errada (`m.id = materiaId`). Os inserts omitem 5 colunas `NOT NULL`. O `ON DUPLICATE KEY` não tem chave única, então sempre duplica. O `bind_param("iisssi")` com 5 variáveis dá *fatal*. O front chama `?acao=carregarAlunos` e `?acao=carregarFiltros`, ações que não existem. Mostra `display_errors=1`. |
| Lançar notas | `php/professor/notas.php` | 🔴 | Não exige login. O insert omite `disciplina_id`, `turma_id` e `modulo_id` (`NOT NULL`). Não há chave única para o *upsert*. **Confia na média calculada no navegador.** |
| Criar atividade | `php/professor/lancarAtividade.php` | 🔴 | Insere só título, descrição e arquivo, e faltam 5 colunas `NOT NULL`. O arquivo é salvo com nome original (sobrescreve outros). O modelo está errado: `atividade.aluno_id` faz a atividade pertencer a **um aluno**, não à turma. |
| Editar / excluir atividade | `salvarAtividade.php`, `excluirAtividade.php` | 🟡/⚠️ | Funcionam, mas **sem login e sem checar o dono**. Qualquer pessoa altera ou apaga qualquer atividade. A exclusão é por `GET` (CSRF trivial). |
| Feedback de atividade | `pages/professor/feedback.php` | 🟡/⚠️ | **SQL injection** (`$atividadeId` concatenado). |
| Histórico / desempenho de alunos | `php/professor/historico.php` | 🔴 | Usa colunas inexistentes (`usuarios.media_geral`, `d.id_disciplina`, `notas.nota`) e **lista todos os alunos da escola**, não só os do professor. |
| Dashboard / gráficos | `pages/professor/dashboard/*`, `php/professor/dashboard/progresso.php` | 🔴/🟡 | `progresso.php` conecta com o usuário `'username'` e consulta colunas que não existem. As páginas contam totais globais e leem tabelas de "desempenho" com dados pré-calculados à mão. |
| Matérias / alunos / professores | `pages/professor/materias.php`, `detalhes/*` | 🟡 | `SELECT * FROM materias` traz tudo, sem filtrar pelo professor. Os detalhes consultam colunas inexistentes (`materia_id` em `turma`/`avaliacao`, `professor_nome`). |
| Enviar notificação | `php/global/enviarNotificacoes.php` | 🔴 | Não exige login e recebe `user_id` livre pelo POST. `tipo_usuarios` é montado concatenando os 4 papéis (enum inválido). Faltam `canais` e `frequencia_notif`, que são `NOT NULL`. |
| Atribuir aluno a turma | `php/professor/seleção_alunos.php` | 🔴 | Inclui `conexao.php`, que faz DDL e `echo`. Faltam colunas `NOT NULL` em `matricula`. |
| Perfil | `php/professor/perfil.php` | 🟡 | Mesmos bugs do perfil do aluno (colunas e IDs errados). |
| Enquetes / documentos / secretaria / suporte | `pages/professor/*` | 🟡/⚪ | Só leitura. Os formulários apontam para `php/professor/documentos.php`, que não existe. |

### 4.4 Diretor e coordenador (telas duplicadas)

| Funcionalidade | Arquivo(s) | Estado | Análise da lógica |
|---|---|---|---|
| Home / dashboard (contadores) | `php/global/funcao.php` | ✅/🟡 | Totais de alunos, professores, cursos e usuários recentes funcionam. `fetchAlunosByStatus` filtra `turma.status` por `'pendente'`/`'risco'`, valores que não existem no enum. |
| Criar curso | `php/diretor/cadastrar_curso.php` | 🔴 | Insere na tabela `cursos`, mas a tabela se chama `curso`. Falta `aluno_id`, que é `NOT NULL`. Não exige login. O upload grava com nome original em `php/diretor/uploads/`, pasta servida pelo Apache. Não grava os campos metodologia, objetivos e critérios, que o formulário coleta. |
| Editar curso | `pages/diretor/cursos/editarcursos.php` | ⚪ | Sem back-end. |
| Excluir curso | `php/diretor/delete_curso.php` | ✅/⚠️ | Funciona, mas por `GET`, sem login e sem papel. Qualquer pessoa apaga cursos. Usa SQL concatenado (só não é injetável porque faz `intval`). |
| Criar usuário | `pages/diretor/usuarios/criaruser.php` | ⚪ | O formulário posta para `adicionarusuario.html`, que não existe. **Não há como o diretor criar usuários.** |
| Listar / gerenciar usuários (aluno, docente, coordenador) | `pages/diretor/usuarios/*` | ⚪ | Dados fixos no front. |
| Turmas | `php/turmas.php` | 🔴 | O código roda fora do `if` em qualquer request. Insere na coluna `disciplina`, que não existe em `turma`. `$coordenador_id` é indefinido. Redireciona para uma página que não existe. |
| Calendário / eventos | `php/diretor/gerenCalend.php`, `cadastrar_evento.php` | 🔴 | Usam colunas (`nome`, `data_evento`, `horario_*`) e uma tabela (`evento`) que não existem. O calendário do front salva no `localStorage`. |
| Enquetes (criar e ver respostas) | `php/diretor/carregar-*.php` | 🔴 | Conectam nos bancos `samm` e `enquetes` (errados). Consultam a tabela `comentarios`, que não existe, e `opcoes.enquete_id`, quando o schema tem `pergunta_id`. Não existe endpoint para criar enquete. |
| Comunicados | `pages/diretor/comunicado.php` | ⚪ | O formulário aponta para a edição de cursos. Não há back-end. |
| Documentos (receber e solicitar) | `pages/diretor/documentos/*` | ⚪ | Só front. Não existe fluxo de aprovar ou emitir declaração. |
| Relatórios, acompanhamento, desempenho, boletins | `pages/diretor/dashboard/*` | ⚪ | Só front. |
| Secretaria (adicionar informações, satisfação) | `pages/diretor/secretaria/*` | ⚪/🔴 | O formulário `action=""` cai no `validar.php` (ver seção 3). |
| Configurações do sistema (ano letivo, nota mínima, frequência mínima) | `php/diretor/config.php` | 🔴 | Não persiste (não existe linha) e **nenhuma regra do sistema lê esses valores**. |
| Gerar PDF (declaração, certificado) | `php/global/gerarPDF.php`, `pages/doc/*.html` | 🔴 | É um *stub* de teste ("Teste de PDF") com caminho do autoload errado. Os modelos HTML de declaração e certificado são estáticos. |
| Busca de professores | `php/global/search.php` | 🔴 | Consulta `nome`, `cpf`, `rm` e `foto` na tabela `professor`, que não tem essas colunas (elas ficam em `usuarios`). |

---

## 5. Segurança — consolidado

| # | Problema | Onde | Gravidade |
|---|---|---|---|
| 1 | Credencial SMTP real no código | `php/aluno/envioEmail.php` | Crítica |
| 2 | Upload sem validação, numa pasta pública (RCE) | `envioSuporte.php`, `cadastrar_curso.php` | Crítica |
| 3 | Nenhuma autorização por papel. A maioria dos endpoints **nem exige login** (`notas`, `chamada`, `excluirAtividade`, `delete_curso`, `cadastrar_curso`, `enviarNotificacoes`, `envioSuporte`, `search`, `carregar-*`) | `php/**` | Crítica |
| 4 | Cadastro público com escolha de cargo, e o próprio usuário pode trocar o cargo em configurações | `processamento.php`, `config.php` | Crítica |
| 5 | SQL injection | `chamada.php`, `pages/professor/feedback.php`, `pages/aluno/frequencia.php` | Alta |
| 6 | IDOR: acesso e alteração de registros de outros usuários por ID | atividades, cursos, notas | Alta |
| 7 | Sem token CSRF. Exclusões por GET | geral | Alta |
| 8 | XSS: mensagens de erro e dados do usuário vão para `alert('...')` e HTML sem escape | geral | Média |
| 9 | Banco com `root` sem senha. `die()` expõe erro do banco. `display_errors=1` | geral | Média |
| 10 | Sem rate limit no login, sem bloqueio de conta, sem 2FA | `validar.php` | Média |
| 11 | Dados pessoais e hashes no dump versionado; seeds com senha em texto puro | `sql/sam.sql` | Média (LGPD) |

---

## 6. Modelo de dados — problemas

- **Chaves estrangeiras sem sentido**: `turma.aluno_id` (uma turma com *um* aluno?), `curso.aluno_id`, `disciplina.aluno_id`, `materias.aluno_id`. Há ainda **dependências circulares**: `frequencia → declaracao/avaliacao`, `horario → frequencia/declaracao/avaliacao`, `historico_academico → frequencia/declaracao`, `matricula → avaliacao/frequencia/historico`. Na prática é impossível inserir dados consistentes.
- **Conceitos duplicados**: `disciplina` × `materias`; `avaliacao` × `notas`; `relatorio` × `relatorios`; `resposta` × `respostas` × `respostas_usuarios`; `curso` × `propostas_cursos`; `eventos` (agenda pessoal) × calendário escolar; enquete com duas estruturas diferentes.
- **Dados derivados gravados à mão**: `desempenho_alunos`, `desempenho_turmas`, `progresso_academico`, `nota_media`, `frequencia_atual`, `taxa_reprovacao`. Esses números deveriam ser **calculados** a partir de notas e frequências.
- **Entidades que faltam** para uma escola real: ano letivo, período (bimestre/semestre/módulo), oferta de disciplina (turma + disciplina + professor), registro de aula (diário), **responsáveis/pais**, unidade/campus, sala.
- **Notas fixas em `nota1`/`nota2`**: não suporta avaliações configuráveis, pesos nem fórmulas diferentes por escola.
- **Nenhuma coluna de tenant**: o banco atende uma única escola.

---

## 7. O que é preciso para virar um SaaS escolar profissional multi-tenant

### 7.1 Decisão de arquitetura (recomendação)

| Tema | Recomendação | Por quê |
|---|---|---|
| Stack | **Laravel 11+ (PHP 8.3), só API** | Mantém a linguagem que o time já conhece e já traz ORM, migrations, filas, validação, policies, testes, e-mail e storage. Alternativa equivalente: NestJS (Node/TS). |
| Banco | **PostgreSQL** (ou MySQL 8) | Postgres oferece Row-Level Security como segunda camada de isolamento entre tenants. |
| Tenancy | **Banco compartilhado + coluna `escola_id` (tenant_id) em toda tabela de negócio**, com *global scope* obrigatório no ORM e RLS no Postgres | É o modelo mais barato e simples de operar com muitas escolas pequenas e médias. Clientes grandes podem ganhar banco dedicado depois (híbrido). |
| Identificação do tenant | Subdomínio (`escola.sam.app`) ou claim no token | O tenant vem sempre do servidor, nunca de um parâmetro enviado pelo cliente. |
| Autenticação | Laravel Sanctum (SPA/mobile) ou OAuth2/JWT. Refresh token, 2FA opcional, rate limit, bloqueio após tentativas, convite por e-mail (sem cadastro público) | |
| Autorização | **RBAC por tenant** (papéis + permissões, ex.: `spatie/laravel-permission` com *teams*) + **Policies** por recurso (o professor só vê as próprias turmas, o aluno só vê os próprios dados, o responsável só vê os filhos) | |
| API | REST versionada (`/api/v1`), JSON padronizado, paginação, filtros, **documentação OpenAPI/Swagger** | |
| Arquivos | S3/MinIO com URL assinada, antivírus opcional, limite de tipo e tamanho, nome gerado pelo servidor | |
| Assíncrono | Filas (Redis) para e-mail, notificações, geração de PDF e relatórios | |
| Tempo real | WebSocket (Laravel Reverb/Pusher) para chat e notificações | |
| Observabilidade | Logs estruturados, Sentry, métricas, **audit log** (quem alterou nota/frequência, quando, valor antigo e novo) | |
| Qualidade | Migrations e seeders (fim do DDL em runtime), testes automatizados (Pest/PHPUnit) **incluindo testes de isolamento entre tenants**, CI (GitHub Actions), Docker, `.env` para configuração | |
| LGPD | Os dados são de **menores de idade**: base legal, consentimento do responsável, minimização, criptografia de CPF e dados sensíveis, exportação e exclusão de dados, política de retenção, backups criptografados | |

### 7.2 Modelo de domínio proposto (núcleo)

```
PLATAFORMA (fora do tenant)
  escolas(tenant) · planos · assinaturas · unidades/campi · usuarios_plataforma (suporte/superadmin)

IDENTIDADE (por tenant)
  usuarios · vinculos(usuario↔escola, papel) · papeis · permissoes · convites
  tokens/sessões · reset_senha · audit_logs

PESSOAS
  alunos · responsaveis · aluno_responsavel(parentesco, financeiro?, pedagógico?)
  funcionarios(professor, coordenador, diretor, secretaria) · contatos_emergencia · documentos_pessoais

ESTRUTURA ACADÊMICA
  anos_letivos · periodos(bimestre/semestre/módulo) · cursos · matriz_curricular(curso↔disciplina, série/módulo, carga)
  disciplinas · turmas(ano letivo, curso, série, turno, sala) · ofertas(turma+disciplina+professor) · grade_horaria · salas

MATRÍCULA
  matriculas(aluno, turma, ano letivo, status, datas) · rematriculas(workflow) · transferencias · trancamentos

DIÁRIO DE CLASSE
  aulas(oferta, data, conteúdo) · frequencias(aula, aluno, presente, justificativa)
  avaliacoes(oferta, período, tipo, peso, data) · notas(avaliação, aluno, valor)
  regras_avaliacao(por escola: fórmula da média, mínimo, recuperação, % de frequência)
  fechamentos_periodo · conselho_classe · historico_escolar(consolidado no fim do ano)

ENSINO (LMS)
  atividades(oferta, prazo) · entregas(atividade, aluno, arquivo, nota, feedback) · materiais

COMUNICAÇÃO
  comunicados(público-alvo: escola/turma/papel/aluno) · notificacoes(in-app/email/push, lida_em)
  conversas · participantes · mensagens · enquetes · perguntas · opcoes · respostas

SECRETARIA
  solicitacoes_documento(tipo, status, protocolo, responsável) · documentos_emitidos(PDF + hash/QR de validação)
  calendario_escolar(eventos com escopo) · faq/informações

OPCIONAIS (diferenciais comerciais)
  financeiro(mensalidades, boleto/PIX, inadimplência) · ocorrências disciplinares · biblioteca
  portal/app do responsável · integração com Educacenso/INEP · BI/relatórios
```

Regras que precisam ficar **no back-end**, nunca no cliente: cálculo de média e situação, percentual de frequência, janela de rematrícula (configurável por ano letivo), bloqueio de edição de nota depois do fechamento do período, geração de protocolo, quem pode ver o quê.

### 7.3 Módulos da API (equivalência com as telas atuais)

| Módulo da API | Telas atuais que ele atende |
|---|---|
| `auth` | login, esqueci a senha, reset, logout, convite |
| `me` | perfil, configurações, foto, senha, preferências de notificação |
| `admin/escola` | configurações do sistema (ano letivo, regras de avaliação) |
| `usuarios` | criar, gerenciar e listar aluno, docente e coordenador |
| `cursos`, `disciplinas`, `turmas`, `ofertas`, `grade` | cursos (criar/editar/excluir), turmas, cronograma |
| `matriculas` | atribuir aluno à turma, rematrícula |
| `diario` (aulas, frequência, avaliações, notas) | chamada, boletim do professor, lançar notas |
| `boletim`, `historico` | boletim, frequência e histórico do aluno |
| `atividades`, `entregas`, `materiais` | aulas/matérias do aluno, atividades e feedback do professor |
| `comunicados`, `notificacoes` | comunicado, notificações |
| `chat` | chat (todos os perfis) |
| `enquetes` | criar enquete, responder, ver respostas, satisfação |
| `secretaria` | solicitar e receber documentos, declarações, FAQ, suporte |
| `calendario` | calendário do diretor e eventos do aluno |
| `relatorios` | dashboards, desempenho, acompanhamento, relatórios |

---

## 8. Plano de execução sugerido

| Fase | Entregas |
|---|---|
| **0. Higiene (dias)** | Trocar a senha do Gmail. Tirar dados pessoais, uploads e dump do repositório. Criar `.env.example`. Congelar o código atual numa branch `legacy-tcc`. |
| **1. Fundação** | Projeto Laravel API, Docker, CI. Tenancy (`escola_id` + global scope + testes de isolamento). Auth (Sanctum, convite, reset, rate limit). RBAC + policies. Audit log. OpenAPI. |
| **2. Núcleo acadêmico** | Ano letivo e períodos, cursos, disciplinas, turmas, ofertas, grade horária, matrículas, cadastro de usuários e responsáveis. |
| **3. Diário de classe** | Aulas, chamada, avaliações e notas com regras configuráveis, fechamento de período, boletim e histórico calculados. |
| **4. Comunicação e secretaria** | Comunicados, notificações (filas + e-mail), chat em tempo real, enquetes, solicitações de documento com emissão de PDF validável. |
| **5. Produto SaaS** | Onboarding de escola, planos e assinatura, painel superadmin, relatórios e dashboards, backups, monitoramento, adequação à LGPD. |
| **6. Diferenciais** | App/portal do responsável, financeiro, integrações (Educacenso), BI. |

---

## 9. Sobre "retirar o front"

Hoje não existe fronteira entre front e back-end. A lógica de banco está **dentro das páginas** (`pages/**/*.php`) e os scripts de `php/` respondem com HTML e JavaScript. Por isso, apagar o front também apaga boa parte do back-end.

O caminho recomendado:

1. Manter o código atual numa branch `legacy-tcc` como referência (telas = requisitos).
2. Criar o back-end novo (API) do zero, seguindo as seções 7 e 8.
3. No repositório novo **não entram**: `assets/` (img, scss, js), `pages/`, `index.html`, `texto/`, `uploads/`, `assets/img/uploads/`, `sam.session.sql`. Do código atual, só serve como referência o conjunto de regras e campos mapeados na seção 4.
