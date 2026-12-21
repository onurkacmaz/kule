# syntax=docker/dockerfile:1

# The browser runner: a small Node service around Playwright's Chromium.
# It publishes no port; the Laravel network reaches it through the compose
# network, authorized by BROWSER_RUNNER_TOKEN.

FROM node:22-bookworm-slim AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY tsconfig.json ./
COPY src ./src
RUN npm run build

# The official Playwright image carries the pinned browsers.
FROM mcr.microsoft.com/playwright:v1.66.1-noble
WORKDIR /app
ENV NODE_ENV=production
COPY package.json package-lock.json ./
RUN npm ci --omit=dev
COPY --from=build /app/dist ./dist
USER pwuser
EXPOSE 8085
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
  CMD node -e "fetch('http://127.0.0.1:8085/healthz').then(r=>process.exit(r.ok?0:1)).catch(()=>process.exit(1))"
CMD ["node", "dist/server.js"]
