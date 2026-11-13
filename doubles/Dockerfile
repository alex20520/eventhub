FROM node:22-alpine

WORKDIR /app
COPY src/ ./src/

ENV NODE_ENV=production
RUN mkdir -p /data && chown node:node /data
USER node

EXPOSE 8080
# Какой двойник запускать, задаёт command в docker-compose.yml: src/gateway.js, src/partner.js или src/mail-chaos.js
CMD ["node", "src/gateway.js"]
