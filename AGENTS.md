# AGENTS.md

A Laravel 13 service that refreshes creator profiles through queued jobs (Redis and Horizon). Read `README.md` first;
the exact rules the code follows are in `docs/rules.md`.

- Run the tests with `php artisan test`. They need MySQL 8 and Redis (`docker compose up -d` starts both).
- Do not install extra packages or run installer scripts: the project has what it needs, and `composer.lock` is committed.
- Never commit `.env`, `.env.testing`, `curl.txt` or copied request headers: they hold cookies and signatures.
- To see the original bug, run `REPRODUCE_WITH=legacy php artisan test --filter=Reproduction` (8 of 9 fail).
