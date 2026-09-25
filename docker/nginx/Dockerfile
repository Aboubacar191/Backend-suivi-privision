# Image du proxy HTTP place devant le service PHP-FPM "app"
# (docker-compose.prod.yml). Aucun code applicatif ici : nginx ne sert que
# de passerelle fastcgi (voir default.conf). Version epinglee, digest
# compris -- jamais "latest".
FROM nginx:1.27.4-alpine@sha256:4ff102c5d78d254a6f0da062b3cf39eaf07f01eec0927fd21e219d0af8bc0591

COPY default.conf /etc/nginx/conf.d/default.conf

# Ecoute sur un port NON privilegie (8080) avec un proprietaire non-root de
# bout en bout. L'image officielle nginx demarre le PROCESSUS MAITRE en root
# uniquement pour pouvoir se lier au port 80 puis abandonner ses privileges
# pour les workers (directive "user" de nginx.conf). En fixant nous-memes le
# port d'ecoute au-dessus de 1024 et en preparant les repertoires
# d'ecriture AVANT de changer d'utilisateur, le processus MAITRE lui-meme
# n'a jamais besoin de root -- la directive "user" du nginx.conf par defaut
# devient sans effet (avertissement inoffensif au demarrage, verifie).
# MESURE le 25/09/2026 : conteneur demarre avec USER nginx (uid 101), HTTP
# 200 obtenu sur ce montage exact.
RUN mkdir -p /var/cache/nginx/client_temp /var/cache/nginx/proxy_temp \
             /var/cache/nginx/fastcgi_temp /var/cache/nginx/uwsgi_temp \
             /var/cache/nginx/scgi_temp \
 && chown -R nginx:nginx /var/cache/nginx /var/log/nginx /run \
 && touch /run/nginx.pid && chown nginx:nginx /run/nginx.pid

USER nginx
EXPOSE 8080

# Sonde de sante : sans elle, l'orchestrateur croit le conteneur vivant tant
# que le processus existe, meme s'il ne repond plus. Verifie le proxy
# lui-meme (/healthz, servi localement par default.conf), pas le service
# "app" en aval -- deux sondes, deux responsabilites.
HEALTHCHECK --interval=30s --timeout=3s --start-period=10s --retries=3 \
  CMD wget -q -O /dev/null --spider http://127.0.0.1:8080/healthz || exit 1

CMD ["nginx", "-g", "daemon off;"]
