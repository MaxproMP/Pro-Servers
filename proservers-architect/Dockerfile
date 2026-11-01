FROM node:22.23.4-bookworm-slim

WORKDIR /usr/src/app

COPY package*.json ./
RUN npm ci --omit=dev

COPY . .

# La auditoría se escribe en /usr/src/app/data (montar un volumen para conservarla)
CMD ["node", "index.js"]
