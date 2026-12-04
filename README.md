# SAM — API de gestão escolar (PHP puro, multi-escola)

API REST em PHP 8.2 sem framework. Várias escolas usam a mesma instalação, e cada uma enxerga só os próprios dados.

## Instalação

```bash
cp .env.example .env              # ajuste DB_* (o banco padrão é sam_v2)
php bin/sam key:generate          # chave de criptografia (CPF) — guarde, não troque depois
php bin/sam migrate               # cria o banco e aplica as migrações
php bin/sam seed                  # escola de demonstração (senha de todos: Senha@123)
php -S localhost:8000 -t public public/index.php
```

- O **Composer** é opcional. Rode `composer install` só se for enviar e-mail por SMTP, porque isso usa o PHPMailer. O PDF é gerado pelo próprio projeto.
- A **fila de e-mails** é processada com `php bin/sam worker`, deixado rodando ou chamado pelo agendador com `--once`.
- Para criar um **superadmin**: `php bin/sam superadmin:create --email=voce@exemplo.com --nome="Seu Nome"`.
- Para **ver todas as rotas**: `php bin/sam routes`.

### Docker (igual à produção, MySQL 8)

```bash
export APP_KEY=$(grep ^APP_KEY= .env | cut -d= -f2-)
docker compose up -d --build
docker compose run --rm api php bin/sam migrate
docker compose run --rm api php bin/sam seed
```

Deploy no Google Cloud (Cloud Run, Cloud SQL, Cloud Storage, FCM e Firebase Hosting): [docs/deploy-gcp.md](docs/deploy-gcp.md). Próximas fases do produto: [docs/roadmap.md](docs/roadmap.md).

### Testes

```bash
cp .env.example .env.testing   # APP_ENV=testing, MAIL_DRIVER=array, DB_DATABASE=sam_v2_test
APP_ENV=testing php bin/sam key:generate
php tests/run.php
```

Os testes **apagam e recriam** o banco do `.env.testing`. São 34 testes de ponta a ponta, cobrindo:

- login, bloqueio por tentativas e convite;
- isolamento entre escolas e permissões por papel;
- cálculo do boletim e trava de período fechado;
- auditoria, enquetes e secretaria (declaração, rematrícula);
- chat e encerramento do ano.

## Arquitetura

```
public/index.php        entrada HTTP
bootstrap.php           autoload, .env, fuso, rotas
routes.php              todas as rotas (/api/v1)
bin/sam                 CLI: migrate, migrate:fresh, seed, key:generate, superadmin:create, worker, routes
src/Core/               núcleo: Router, App, Request/Response, Db/Query, Validator, Crypto, Storage, Fila, Mailer, Pdf, Auditoria
src/Http/Middleware/    auth, escola, papel:..., superadmin
src/Dominio/            regras compartilhadas: Acesso (políticas), Boletim, Documentos, Notificador, Pessoas
src/Modules/<Área>/     controllers por área (Auth, Academico, Pessoas, Diario, Ensino, Comunicacao, Secretaria, Painel, Plataforma)
database/migrations/    SQL puro: tabelas, visões e gatilhos
storage/                arquivos enviados e logs (fora da pasta pública)
```

### Isolamento entre escolas e segurança

- **A escola vem sempre do token, nunca do cliente.** Todo `Db::table()` aplica `escola_id = ?` automaticamente. Sem escola definida, a consulta falha em vez de vazar dados.
- **No banco, as chaves estrangeiras são compostas** (`(escola_id, x_id)`). Assim, um registro não consegue apontar para dado de outra escola, nem por SQL direto.
- **Login:**
  - o token é aleatório e só o hash SHA-256 é guardado;
  - há bloqueio após 5 tentativas erradas em 15 minutos;
  - não existe cadastro público: as contas nascem por convite.
- **Papéis:** diretor, coordenador, secretaria, professor, aluno e responsável. O papel é lido do vínculo a cada requisição.
- **Políticas finas ficam em `Dominio/Acesso`:**
  - o professor só acessa as turmas em que leciona;
  - o aluno só acessa os próprios dados;
  - o responsável só acessa os filhos com acesso pedagógico.
- **Proteção de dados:**
  - o CPF é gravado cifrado (AES-256-GCM), com um índice HMAC para busca;
  - as respostas mostram o CPF mascarado;
  - a validação pública de documento expõe só o primeiro nome e as iniciais.
- **Contas são globais e só a própria pessoa edita seus dados:** escolas só vinculam alguém por convite aceito, e convites são isolados por escola.
- **Limites de tentativas e de uso:**
  - login: por IP + e-mail, por conta (contra ataque distribuído) e por IP;
  - escritas e uploads: por usuário.
- **Produção falha fechada:** a API não sobe com debug, CORS `*`, chave inválida ou e-mail em log. Todas as respostas levam HSTS, CSP e `Cache-Control: no-store`.
- **Uploads:** o tipo é conferido pelo conteúdo (finfo, lista permitida), os arquivos ficam fora de `public/` e o download só ocorre por rota com permissão.

### Formato das respostas

- **Sucesso:** `{"data": ..., "meta": ...}`.
- **Erro:** `{"erro": {"codigo": "...", "mensagem": "...", "detalhes": {...}}}`.
  - 401: não autenticado;
  - 403: sem permissão;
  - 404: não encontrado (também usado para dado de outra pessoa);
  - 409: conflito ou duplicidade;
  - 422: validação ou regra de negócio;
  - 429: muitas tentativas.

## Banco de dados

O banco tem **39 tabelas (+ controle de migrações), 6 visões e 26 gatilhos**. A regra é: o que pode ser calculado não é gravado.

### Visões (cálculos que antes eram gravados ou refeitos em cada tela)

| Visão | O que entrega |
|---|---|
| `vw_frequencia` | aulas, faltas e percentual por aluno e oferta |
| `vw_media_periodo` | média ponderada por período, normalizada para a escala do ano, já considerando a recuperação |
| `vw_media_final` | média final do aluno na oferta |
| `vw_ano_final` | indica se o ano já tem resultado final (todos os períodos fechados ou o ano encerrado) |
| `vw_boletim` | uma linha por matrícula × disciplina: média, frequência, situação e risco |
| `vw_alunos_em_risco` | alunos abaixo da média ou da frequência mínima |

As regras de avaliação ficam na **etapa de ensino** da turma. Antes havia média 5 numa tela e 7 em outra. Assim, infantil, fundamental e médio convivem na mesma escola e no mesmo ano letivo:

| Forma | Etapa típica | Como funciona |
|---|---|---|
| `nota` | fundamental II, médio | notas numéricas, média ponderada, recuperação |
| `conceito` | fundamental I | o professor lança A..E; a média usa o "valor" de cada conceito e volta a ser conceito pelo "mínimo" |
| `parecer` | educação infantil | parecer descritivo por período (geral ou por disciplina); aprova só pela frequência (padrão de 60%) |

Toda escola nova nasce com 4 etapas padrão, que a gestão ajusta em `/etapas`. As regras **congelam** (gatilho) quando o ano em curso já tem nota lançada ou período fechado.

### Gatilhos (regras que valem até para SQL direto no banco)

- **Período fechado:**
  - bloqueia inserir, alterar ou apagar nota, avaliação, aula e chamada;
  - a API devolve 422 com o código `periodo_fechado`.
- **Nota acima do máximo da avaliação:** é recusada.
- **Auditoria automática:** registra quem alterou, e o IP, em notas, frequências, matrículas e vínculos.
- **Chat:** a última mensagem atualiza a conversa.

### Tabelas unificadas

| Antes | Agora |
|---|---|
| tokens de API, convites e reset de senha | `tokens` (coluna `tipo`) |
| comunicados, FAQ, informações da secretaria e regulamentos | `publicacoes` (coluna `categoria`) |
| atividades e materiais | `atividades` (coluna `tipo`) |
| pedidos de documento, rematrícula, chamados de suporte e documentos emitidos | `solicitacoes` (protocolo, status e código de validação) |
| perguntas, opções e respostas de enquete | `enquetes.perguntas` e `enquete_respostas.respostas` (JSON) |
| contatos de emergência | `aluno_responsavel.contato_emergencia` |

### Robustez

- **Valores e datas:** `CHECK` em notas, pesos, datas, frequência mínima e horários.
- **Unicidade:**
  - uma nota por aluno e avaliação;
  - uma presença por aluno e aula;
  - uma resposta por pessoa e enquete.
- **Matrícula ativa:** uma só por aluno e ano, garantida por coluna gerada `chave_ativa` com índice único.
- **Histórico:** `resultados_finais` guarda uma foto do boletim no encerramento do ano. É a única coisa calculada que fica gravada, porque o histórico oficial não pode mudar se as regras mudarem depois.

## Principais rotas (prefixo `/api/v1`)

| Área | Rotas |
|---|---|
| Público | `POST /auth/login`, `/auth/esqueci-senha`, `/auth/redefinir-senha`, `GET/POST /convites/{token}`, `GET /documentos/validar/{codigo}` |
| Sessão | `/me`, `/me/senha`, `/me/escolas`, `/auth/trocar-escola`, `/auth/logout(-todos)` |
| Plataforma | `/plataforma/escolas` (superadmin: cria escola e convida diretor) |
| Acadêmico | `/anos-letivos`, `/periodos/{id}/fechar`, `/cursos`, `/disciplinas`, `/turmas`, `/ofertas`, `/grade` |
| Pessoas | `/usuarios`, `/alunos`, `/alunos/{id}/responsaveis`, `/matriculas` |
| Etapas | `/etapas` (forma de avaliar, escala, conceitos) |
| Diário | `/ofertas/{id}/aulas`, `/aulas/{id}/chamada`, `/ofertas/{id}/avaliacoes`, `/avaliacoes/{id}/notas`, `/turmas/{id}/pareceres` |
| Resultados | `/boletim`, `/frequencia`, `/historico`, `/ofertas/{id}/mapa`, `/relatorios/...`, `/painel` |
| Ensino | `/atividades`, `/atividades/{id}/entrega`, `/entregas/{id}/correcao`, `/ofertas/{id}/materiais` |
| Comunicação | `/comunicados`, `/notificacoes`, `/conversas`, `/enquetes`, `/eventos` |
| Secretaria | `/informacoes`, `/solicitacoes`, `/solicitacoes/{id}/atender`, `/documentos` |
