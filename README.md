# CiViTas - Backend

API Laravel para gerenciamento de projetos, equipes, tarefas e workspaces.

## Requisitos
Git, Docker, Docker Compose e WSL no Windows.

## Primeira instalacao

    cp -n .env.example .env
    docker compose --profile local-db up -d --build
    docker compose exec laravel composer install
    docker compose exec laravel php artisan key:generate
    docker compose exec postgres pg_isready -U civitas
    docker compose exec laravel php artisan migrate

Gere a APP_KEY somente se estiver vazia.
Aguarde o PostgreSQL estar disponivel antes das migrations.

## Enderecos locais
- API: http://localhost:8080/api
- Frontend: http://localhost:3000

## Atualizacoes

    git pull --ff-only origin main
    docker compose --profile local-db up -d --build
    docker compose exec laravel composer install
    docker compose exec laravel php artisan migrate

## Testes

    bash scripts/test.sh
    bash scripts/test-pgsql.sh
    docker compose exec -T laravel ./vendor/bin/pint --test

## Email e seguranca
O MAIL_MAILER=log registra emails nos logs locais.
Configure SMTP proprio para envio real.
Nunca publique o .env ou credenciais pessoais.
Nao execute migrate:fresh ou docker compose down -v em bancos com dados importantes.
Em producao, utilize HTTPS, senhas exclusivas e APP_DEBUG=false.
