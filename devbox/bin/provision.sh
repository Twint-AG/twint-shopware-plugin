#!/usr/bin/env bash
# One-time-per-instance provisioning for HTTPS behind Traefik:
#   - trust the proxy so Shopware honours X-Forwarded-Proto (https via Traefik TLS)
#   - point the sales-channel domain at https://swXX-$DOMAIN_BASE
# Idempotent. Usage: provision.sh [all|sw65|sw66|sw67|sw67x|a,b]
#   all = core instances only (sw65 sw66 sw67). The flex instance sw67x is normally
#   provisioned by `deploy.sh --only sw67x …` (recreate); it can be named here too.
set -euo pipefail
. "$(dirname "${BASH_SOURCE[0]}")/_lib.sh"
load_env

resolve_targets "${1:-all}"
for inst in "${RESOLVED_TARGETS[@]}"; do
  host="${inst}-${DOMAIN_BASE}"

  # Shopware (and MySQL) come up asynchronously after the container starts.
  wait_sw_ready "$inst"

  echo "==> [$inst] trusting proxy forwarded headers (for https via Traefik)"
  # Traefik terminates TLS and forwards http + X-Forwarded-Proto=https. Shopware
  # must trust the proxy or it sees http, mismatches the https sales-channel
  # domain, and redirect-loops. Trust the private (docker) ranges.
  dc --profile extended exec -T "$inst" bash -lc 'cat > /var/www/html/config/packages/z-devbox-proxy.yaml <<YAML
framework:
    trusted_proxies: "172.16.0.0/12,10.0.0.0/8,192.168.0.0/16"
    trusted_headers: ["x-forwarded-for", "x-forwarded-host", "x-forwarded-proto", "x-forwarded-port", "x-forwarded-prefix"]
YAML'

  echo "==> [$inst] set sales-channel domain -> https://$host"
  dc --profile extended exec -T "$inst" php bin/console sales-channel:update:domain "$host"
  # update:domain keeps the existing scheme; force https for the storefront domain.
  dc --profile extended exec -T "$inst" bash -lc "mysql -h127.0.0.1 -uroot -proot shopware -e \"UPDATE sales_channel_domain SET url=CONCAT('https://',SUBSTRING_INDEX(url,'://',-1)) WHERE url LIKE 'http://%';\""

  # Force ALL Shopware mail to the shared Mailpit catcher. Two independent
  # things route mail away from it on a fresh/imported instance:
  #
  # 1. core.mailerSettings.emailAgent: a non-empty value ('local'/'smtp') makes
  #    Shopware IGNORE MAILER_DSN and send via sendmail/an external SMTP — this
  #    appears when an instance's DB is imported from a prod/staging dump. Clear
  #    it so Shopware falls back to MAILER_DSN.
  #
  # 2. MAILER_DSN in the container .env: php-fpm defaults to clear_env=yes, so
  #    web/admin requests do NOT inherit the MAILER_DSN we set in compose.yaml —
  #    they read the baked .env instead, which dockware ships as
  #    smtp://127.0.0.1:1025 (dockware's OWN in-container MailCatcher). So CLI
  #    mail reaches our Mailpit but storefront/admin mail silently lands in
  #    dockware's local catcher. Rewrite .env to point at the shared mailpit.
  echo "==> [$inst] force mailer -> Mailpit (clear emailAgent + point .env MAILER_DSN at mailpit)"
  dc --profile extended exec -T "$inst" php bin/console system:config:set core.mailerSettings.emailAgent ""
  dc --profile extended exec -T "$inst" bash -lc "sed -i 's#^MAILER_DSN=.*#MAILER_DSN=smtp://mailpit:1025#' /var/www/html/.env"

  echo "==> [$inst] cache:clear"
  dc --profile extended exec -T "$inst" php bin/console cache:clear -q

  if is_flex "$inst"; then apply_twint_credentials "$inst"; fi
  echo "==> [$inst] provisioned: PHP $(dc --profile extended exec -T "$inst" php -r 'echo PHP_VERSION;') · $(dc --profile extended exec -T "$inst" php bin/console --version | head -1)"
done
