#!/usr/bin/env bash
# is-latest-commit.sh <rama> <entorno>
#
# Desde un job de despliegue del workflow `cd`: ¿el commit de esta corrida sigue siendo el último de la rama? Si no, deja
# `skip=true` en la salida del paso y un aviso. Dos merges seguidos corren en paralelo y el más viejo puede terminar de
# último: sin esto dejaría el entorno en una versión anterior. Con `main` pasa además al aprobar: si se aprueba la
# corrida vieja después de la nueva. Los pasos corren después de la aprobación, así que se mira la rama al desplegar.
#
# Staging lo llama solo en el primer intento: relanzar su job a mano (intento 2 o más) despliega, porque es volver
# atrás. Producción lo llama en todos los intentos: allí un relanzamiento puede ser recuperar una corrida fallida, no
# volver atrás (ver el encabezado de cd.yml).
#
# Variables: GH_TOKEN, y las que pone GitHub (GITHUB_REPOSITORY, GITHUB_SHA, GITHUB_OUTPUT).
set -Eeuo pipefail

readonly BRANCH="${1:?falta la rama}" ENVIRONMENT="${2:?falta el entorno}"

tip="$(gh api "repos/$GITHUB_REPOSITORY/branches/$BRANCH" --jq .commit.sha)"
# Una respuesta inesperada no debe parecer «hay un commit más nuevo» y saltarse el despliegue en verde.
[[ "$tip" =~ ^[0-9a-f]{40}$ ]] || {
    echo "::error title=No se pudo leer $BRANCH::GitHub devolvió «$tip» en vez del último commit."
    exit 1
}
if [[ "$tip" != "$GITHUB_SHA" ]]; then
    echo "skip=true" >>"$GITHUB_OUTPUT"
    echo "::notice title=$ENVIRONMENT no cambia::$BRANCH ya va en $tip: lo despliega su propia corrida."
fi
