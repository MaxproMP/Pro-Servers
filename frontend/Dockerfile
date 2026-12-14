FROM nginx:alpine
COPY . /usr/share/nginx/html
# El HTML se revalida en cada visita (sin esto los navegadores muestran páginas viejas tras un despliegue);
# Imágenes, videos, fuentes, estilos y scripts: caché de 30 días (al cambiar un CSS/JS, subir su ?v= en el HTML).
RUN printf '%s\n' 'map $uri $ps_cache { default ""; ~*\.html$ "no-cache"; ~*\.(?:webp|avif|jpe?g|png|gif|svg|ico|mp4|webm|woff2?|css|js)$ "public, max-age=2592000"; }' > /etc/nginx/conf.d/00-cache.conf \
 && sed -i 's|^\(\s*\)index  index.html index.htm;|&\n\1add_header Cache-Control $ps_cache always;|' /etc/nginx/conf.d/default.conf \
 && nginx -t
EXPOSE 80
