FROM nginx:alpine
COPY . /usr/share/nginx/html
# El HTML se revalida en cada visita (sin esto los navegadores muestran páginas viejas tras un despliegue);
# imágenes, videos, estilos y scripts siguen siendo cacheables.
RUN printf '%s\n' 'map $uri $ps_cache { default ""; ~*\.html$ "no-cache"; }' > /etc/nginx/conf.d/00-cache.conf \
 && sed -i 's|^\(\s*\)index  index.html index.htm;|&\n\1add_header Cache-Control $ps_cache always;|' /etc/nginx/conf.d/default.conf \
 && nginx -t
EXPOSE 80
