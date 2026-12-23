#!/bin/sh
# Point d'entrée du conteneur CodeSearch.
#
# Modes :
#   ZOEKT_SPAWN=1 (docker-compose / local) : zoekt-webserver est lancé en enfant.
#   ZOEKT_SPAWN=0 (K8s sidecar)            : zoekt-webserver tourne dans un
#                                            conteneur voisin du même pod.
set -e

: "${APP_HOST:=0.0.0.0}"
: "${APP_PORT:=8080}"
: "${ZOEKT_SPAWN:=1}"
: "${ZOEKT_ADDR:=127.0.0.1:6070}"
: "${AUTOBUILD:=1}"
: "${DATA_DIR:=/app/data}"

export ZOEKT_ADDR ZOEKT_SPAWN APP_HOST APP_PORT

# Construction initiale si l'index est absent (volume vide au démarrage d'un pod).
if [ "$AUTOBUILD" = "1" ] && [ ! -f "$DATA_DIR/build-info.json" ]; then
    echo "[entrypoint] Index vide — construction initiale (app:build)…"
    php /app/bin/console app:build --no-interaction || \
        echo "[entrypoint] app:build a échoué (dépôts injoignables ? le sidecar zoekt n'est peut-être pas prêt)"
fi

exec php /app/bin/console app:serve --host="$APP_HOST" --port="$APP_PORT" --no-interaction
