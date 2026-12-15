# Enrolment Sync

A PHP 8.4 + PostgreSQL 16 + React/TypeScript tool for synchronizing Student Information System (SIS) CSV exports into PostgreSQL via CLI, HTTP API, Web UI, and an optional stdio MCP server.

## Quick Start (Docker Compose)

```bash
docker compose up --build -d
```

```bash
docker compose exec api composer install --no-interaction --prefer-dist
```

```bash
docker compose exec api composer dump-autoload -o
```

```bash
docker compose up -d --force-recreate api
```

- **Web UI (Vite + React + TypeScript):** http://localhost:5173
- **HTTP API (PHP 8.4):** http://localhost:8080
- **Viewing your PostgreSQL data in a web browser:** http://localhost:8081/ 
- **PostgreSQL 16:** `localhost:5432` (`DB_USER=sync`, `DB_PASSWORD=sync`, `DB_NAME=sync`)

## CLI Usage

```bash
# Initialize / migrate PostgreSQL schema
docker compose exec api php bin/sync create-schema

# Dry-run with JSON diff output
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --dry-run --format=json

# Apply import with human-readable summary
docker compose exec api php bin/sync import --file sample/enrolments_sample.csv --format=text
```

## Running Tests

```bash
docker compose exec api composer install
```
```bash
docker compose exec api ./vendor/bin/phpunit tests                                                  
```


## Upload a file containing 200,000 rows using cmd

```bash
docker compose exec api php bin/sync import --file sample/enrolments_200000.csv --dry-run --format=json > preview_all.json                                                  
```
Note: view it by opening the preview in preview_all.json

## Empty All Enrolment Sync Tables using cmd

```bash
docker compose exec db psql -U sync -d sync -c "TRUNCATE TABLE enrolments, courses, users RESTART IDENTITY CASCADE;"

```

Check if all tables are empty :

```bash
docker compose exec db psql -U sync -d sync -c "SELECT 'users' AS tbl, count(*) FROM users UNION ALL SELECT 'courses', count(*) FROM courses UNION ALL SELECT 'enrolments', count(*) FROM enrolments;"
```
```bash
docker compose exec db psql -U sync -d sync -c "SELECT relname AS table_name, n_live_tup AS approx_rows FROM pg_stat_user_tables WHERE schemaname = 'public' ORDER BY relname;"
```

## MCP Server (stdio)

```bash
docker compose exec -T api php bin/mcp-server
```

Exposes `preview_import` (issues a file-bound HMAC `preview_token`) and `apply_import` (refuses execution unless given the valid token for that exact file).

## Configuration

| Variable | Default | Description |
| :--- | :--- | :--- |
| `DB_HOST` | `127.0.0.1` (`db` in Compose) | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL port |
| `DB_NAME` | `sync` | Database name |
| `DB_USER` | `sync` | Database user |
| `DB_PASSWORD` | `sync` | Database password |
| `APP_SECRET` | `local-dev-secret-change-me` | HMAC secret signing preview tokens |


## CSV Example

located in the sample folder