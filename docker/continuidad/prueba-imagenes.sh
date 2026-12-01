#!/bin/bash
# PRUEBA P04 — Recuperación de imágenes del catálogo.
#
#   1. Sincroniza el espejo (respaldo:sincronizar-archivos).
#   2. Elige la foto de un producto y comprueba que se ve (HTTP 200).
#   3. La borra "por error" y comprueba que deja de verse (cualquier código distinto de 200).
#   4. La restaura desde el espejo (respaldo:restaurar-archivos) y vuelve a comprobar.
#
# Uso: docker/continuidad/prueba-imagenes.sh
source "$(dirname "$0")/comun.sh"

puerto="$(grep -E '^FORWARD_BALANCER_PORT=' .env | cut -d= -f2 || true)"
puerto="${puerto:-8000}"
artisan() { dc exec -T laravel.nodo2 php artisan "$@"; }
codigo() { curl -s -o /dev/null -m 5 -w '%{http_code}' "http://localhost:${puerto}/storage/$1"; }

paso "1. Sincronizando el espejo de imágenes"
artisan respaldo:sincronizar-archivos | sed 's/^/  /'

imagen="$(sql mysql -N -e "SELECT imagen FROM \`${DB_DATABASE}\`.productos WHERE imagen IS NOT NULL ORDER BY id LIMIT 1" 2>/dev/null)"
[[ -n "$imagen" ]] || { fallo "Ningún producto tiene imagen"; exit 1; }
producto="$(sql mysql -N -e "SELECT nombre FROM \`${DB_DATABASE}\`.productos WHERE imagen = '${imagen}' LIMIT 1" 2>/dev/null)"

paso "2. Foto del producto «${producto}»: storage/${imagen}"
antes="$(codigo "$imagen")"
echo "  GET /storage/${imagen} → HTTP ${antes}"

paso "3. Borrado accidental de la imagen"
rm -f "storage/app/public/${imagen}"
borrada="$(codigo "$imagen")"
echo "  GET /storage/${imagen} → HTTP ${borrada}"

paso "4. Restauración desde el espejo"
inicio=$SECONDS
artisan respaldo:restaurar-archivos | sed 's/^/  /'
despues="$(codigo "$imagen")"
echo "  GET /storage/${imagen} → HTTP ${despues}"

echo
if [[ "$antes" == "200" && "$borrada" != "200" && "$despues" == "200" ]]; then
    ok "P04 superada: la imagen se recuperó en $((SECONDS - inicio)) s y el catálogo la vuelve a mostrar"
else
    fallo "P04 fallida (antes=${antes}, borrada=${borrada}, después=${despues})"
    exit 1
fi
