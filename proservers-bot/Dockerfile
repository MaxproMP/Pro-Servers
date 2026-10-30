FROM node:22.23.4-bookworm-slim

WORKDIR /usr/src/app

COPY package*.json ./
RUN npm ci --omit=dev

COPY . .

# Exponemos el puerto 3001 para que Node le mande el webhook al bot
EXPOSE 3001

CMD ["node", "index.js"]