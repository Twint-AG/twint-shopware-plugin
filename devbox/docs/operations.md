# Operations

## Lifecycle
```bash
bin/up.sh [all|swXX]     # (re)generate the Traefik htpasswd, then start
bin/down.sh [all|swXX]   # stop — DATA IS PRESERVED (never uses -v)
bin/logs.sh [all|swXX]   # follow logs
bin/shell.sh <swXX>      # bash inside an instance
bin/versions.sh [swXX…]  # PHP / Shopware / TWINT SDK / plugin per instance
```
`all` means the core instances (`sw65 sw66 sw67`). The flex instance `sw67x`
(profile `extended`) is created by `bin/deploy.sh --only sw67x …` and afterwards
started with `bin/up.sh sw67x`; stop it after testing with
`docker compose --profile extended stop sw67x` — the box has 15 GB and no swap.
Flex instances only start when `DEVBOX_MIN_FREE_MB` (`.env`) of RAM is available.
`up.sh` always regenerates `devbox/auth/htpasswd` from `BASIC_AUTH_USER` /
`BASIC_AUTH_PASSWORD` in `.env` before starting the proxy, so changing those
values and re-running `bin/up.sh` rotates the basic-auth credentials for all
instances.

## Data safety
- Each instance persists its **full state** in two named volumes: `swXX_html`
  (`/var/www/html` — Shopware code, config, the Composer-installed plugin, and
  uploaded media all live here) and `swXX_db` (`/var/lib/mysql`). There is no
  separate media volume.
- `bin/down.sh` stops containers but **keeps** volumes. `up.sh` again restores state.
- Data is destroyed only by an explicit manual action:
  ```bash
  docker volume rm devbox_sw66_html devbox_sw66_db   # wipe 6.6 only
  ```
- To reset one instance from scratch: `docker volume rm devbox_swXX_html devbox_swXX_db`
  then `bin/up.sh swXX && bin/provision.sh swXX && bin/deploy.sh`.

## Upgrading a Shopware version (important)
A named volume seeds from the image **only on first creation**. Once `swXX_html`
exists, bumping `SWXX_IMAGE` in `.env` will **not** upgrade that instance — it
keeps the old code from the volume. To actually move to a new dockware tag:
```bash
bin/down.sh swXX
docker volume rm devbox_swXX_html devbox_swXX_db   # discard old code + data
bin/up.sh swXX && bin/provision.sh swXX && bin/deploy.sh
```

## Traefik dashboard
Bound to `127.0.0.1:8080` on the box only (not reachable from the internet).
View it via an SSH tunnel:
```bash
ssh -L 8080:localhost:8080 twint-dev    # then open http://localhost:8080
```

## See also
- [deploy.md](deploy.md) — installing/updating the plugin
- [troubleshooting.md](troubleshooting.md) — common failures
- [architecture.md](architecture.md) — why the stack is shaped this way
