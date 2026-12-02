# Deploy no Google Cloud + Firebase

Arquitetura de produção:

```
App/Front (Firebase Hosting) ──/api/**──▶ Cloud Run "sam-api" (container deste repositório)
                                              │
            Cloud SQL (MySQL 8) ◀─────────────┤  socket /cloudsql/...
            Cloud Storage (bucket privado) ◀──┤  arquivos (GCS_BUCKET)
            Firebase Cloud Messaging ◀────────┘  push (PUSH_DRIVER=fcm)
Cloud Scheduler ──▶ Cloud Run Job "sam-worker" (php bin/sam worker --once), a cada minuto
Secret Manager ──▶ APP_KEY, DB_PASSWORD, MAIL_PASSWORD
```

Usar a mesma região em tudo é o mais simples. Os exemplos abaixo usam `southamerica-east1` (São Paulo), que é bom para LGPD e para latência.

## 1. Projeto e serviços

```bash
gcloud config set project SEU_PROJETO
gcloud services enable run.googleapis.com sqladmin.googleapis.com secretmanager.googleapis.com \
  artifactregistry.googleapis.com cloudscheduler.googleapis.com fcm.googleapis.com
```

O projeto do Firebase é o mesmo projeto do Google Cloud. Para ligar o Firebase, adicione o projeto existente no console do Firebase.

## 2. Banco (Cloud SQL, MySQL 8)

```bash
gcloud sql instances create sam-db --database-version=MYSQL_8_0 --region=southamerica-east1 \
  --tier=db-custom-1-3840 --storage-auto-increase --backup --enable-point-in-time-recovery \
  --database-flags=log_bin_trust_function_creators=on
gcloud sql databases create sam --instance=sam-db --charset=utf8mb4 --collation=utf8mb4_unicode_ci
gcloud sql users create sam --instance=sam-db --password='SENHA_FORTE'
```

- A flag `log_bin_trust_function_creators=on` é **obrigatória**: sem ela, o MySQL com binlog recusa os gatilhos e funções das migrações.
- O usuário `sam` não deve ser root. Ele precisa de: DDL só para as migrações e DML para a API. Se quiser separar as duas coisas, crie dois usuários.
- Não exponha IP público. O Cloud Run conecta pelo conector do Cloud SQL, via socket.

## 3. Bucket de arquivos (privado)

```bash
gcloud storage buckets create gs://SEU_PROJETO-sam-arquivos --location=southamerica-east1 \
  --uniform-bucket-level-access --public-access-prevention
```

- O bucket do Firebase Storage também serve. Nesse caso, use regras que **neguem** todo acesso direto do cliente: os downloads passam pela API, que confere a permissão.
- A conta de serviço do Cloud Run precisa do papel `roles/storage.objectAdmin`, aplicado **somente nesse bucket**.

## 4. Segredos

```bash
php bin/sam key:generate   # localmente, copie o valor gerado
printf '%s' 'base64:...'    | gcloud secrets create sam-app-key --data-file=-
printf '%s' 'SENHA_FORTE'   | gcloud secrets create sam-db-password --data-file=-
printf '%s' 'SENHA_SMTP'    | gcloud secrets create sam-mail-password --data-file=-
```

A `APP_KEY` cifra os CPFs. **Perdê-la ou trocá-la torna esses dados ilegíveis.** Faça backup dela fora do projeto.

## 5. Imagem e serviço

```bash
gcloud artifacts repositories create sam --repository-format=docker --location=southamerica-east1
gcloud builds submit --tag southamerica-east1-docker.pkg.dev/SEU_PROJETO/sam/api:$(git rev-parse --short HEAD)

gcloud run deploy sam-api --region=southamerica-east1 \
  --image=southamerica-east1-docker.pkg.dev/SEU_PROJETO/sam/api:TAG \
  --add-cloudsql-instances=SEU_PROJETO:southamerica-east1:sam-db \
  --set-env-vars=APP_ENV=production,APP_URL=https://app.seudominio.com.br,FRONTEND_URL=https://app.seudominio.com.br,CORS_ORIGINS=https://app.seudominio.com.br,DB_SOCKET=/cloudsql/SEU_PROJETO:southamerica-east1:sam-db,DB_DATABASE=sam,DB_USERNAME=sam,GCS_BUCKET=SEU_PROJETO-sam-arquivos,PUSH_DRIVER=fcm,FIREBASE_PROJECT_ID=SEU_PROJETO,MAIL_DRIVER=smtp,MAIL_HOST=...,MAIL_USERNAME=...,MAIL_FROM_ADDRESS=...,TRUSTED_PROXY_HOPS=1 \
  --set-secrets=APP_KEY=sam-app-key:latest,DB_PASSWORD=sam-db-password:latest,MAIL_PASSWORD=sam-mail-password:latest \
  --min-instances=0 --max-instances=20 --concurrency=40 --cpu=1 --memory=512Mi \
  --ingress=all --allow-unauthenticated
```

- **`--allow-unauthenticated`:** a autenticação é feita pela própria API, com token Bearer.
- **Ingress:** para aceitar tráfego só do Firebase Hosting ou de um load balancer, use `--ingress=internal-and-cloud-load-balancing` com um Load Balancer + Cloud Armor (veja o item 8).
- **Falha fechada:** em produção a API **não sobe** se `APP_KEY` estiver inválida, se `APP_DEBUG` estiver ligado, se `CORS_ORIGINS` tiver `*` ou se o e-mail não for SMTP.

## 6. Migrações e worker (Cloud Run Jobs)

```bash
# Migrações, a cada deploy, antes de liberar o tráfego:
gcloud run jobs create sam-migrate --region=southamerica-east1 --image=...:TAG \
  --command=php --args=bin/sam,migrate \
  --set-cloudsql-instances=... --set-env-vars=... --set-secrets=...
gcloud run jobs execute sam-migrate --region=southamerica-east1 --wait

# Fila (e-mails, push) e faxina, a cada minuto:
gcloud run jobs create sam-worker --region=southamerica-east1 --image=...:TAG \
  --command=php --args=bin/sam,worker,--once --set-cloudsql-instances=... --set-env-vars=... --set-secrets=...
gcloud scheduler jobs create http sam-worker-cron --location=southamerica-east1 --schedule='* * * * *' \
  --uri="https://run.googleapis.com/v2/projects/SEU_PROJETO/locations/southamerica-east1/jobs/sam-worker:run" \
  --http-method=POST --oauth-service-account-email=SCHEDULER_SA@SEU_PROJETO.iam.gserviceaccount.com
```

## 7. Firebase Hosting (front) e push

- **Hosting:** o `firebase.json` deste repositório encaminha `/api/**` para o Cloud Run. Ajuste `public` para a pasta de build do front e rode `firebase deploy --only hosting`. Com front e API no mesmo domínio, não há CORS e o token não cruza origens.
- **Proxy:** atrás do Hosting existem 2 proxies (Hosting e o front-end do Google). Confira nos logs qual IP chega no `X-Forwarded-For` e ajuste `TRUSTED_PROXY_HOPS`, usando 1 ou 2.
- **Push:**
  1. O app pega o token do FCM (SDK do Firebase no Android, iOS ou web).
  2. O app chama `POST /api/v1/me/dispositivos {token, plataforma}`.
  3. No logout, o app chama `POST /api/v1/me/dispositivos/remover`.

  Toda notificação do sistema vira push automaticamente, pelo worker.
- **Permissão do Cloud Run:** a conta de serviço precisa do papel `roles/firebasecloudmessaging.admin`.

## 8. Endurecimento recomendado em produção

- **Cloud Armor** à frente, com um HTTPS Load Balancer:
  - regras OWASP pré-configuradas (`sqli-v33-stable`, `xss-v33-stable`, `lfi`, `rce`, `scannerdetection`);
  - limite por IP;
  - proteção adaptativa contra DDoS de camada 7.
- **Cloud SQL:** IP privado, backups automáticos, recuperação a um ponto no tempo (PITR) e réplica de leitura quando crescer.
- **Contas de serviço:** uma para o serviço da API e outra para os jobs. Cada uma recebe só os papéis de que precisa (menor privilégio).
- **Alertas no Cloud Monitoring:**
  - taxa de 5xx;
  - eventos `login_falhou` nos logs;
  - picos de 429;
  - jobs com `falhou_em`.
- **Imagem e dependências:** varredura da imagem no Artifact Registry e Dependabot para o composer.
