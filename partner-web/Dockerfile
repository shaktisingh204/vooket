# syntax=docker/dockerfile:1.7
#
# Static build of partner-web served by nginx. Build context is the REPO ROOT (so the
# shared nginx config is reachable):
#   docker build -f partner-web/Dockerfile --build-arg VITE_API_BASE_URL=https://api.example.com/api/v1 .
# VITE_* values are baked into the public bundle at build time — never secrets.

FROM node:22-alpine AS build
WORKDIR /app
COPY partner-web/package.json partner-web/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY partner-web/ ./

ARG VITE_API_BASE_URL
ARG VITE_DATA_SOURCE=api
ARG VITE_CUSTOMER_WEB_URL
ARG VITE_REVERB_APP_KEY
ARG VITE_REVERB_HOST
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ENV VITE_API_BASE_URL=$VITE_API_BASE_URL \
    VITE_DATA_SOURCE=$VITE_DATA_SOURCE \
    VITE_CUSTOMER_WEB_URL=$VITE_CUSTOMER_WEB_URL \
    VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY \
    VITE_REVERB_HOST=$VITE_REVERB_HOST \
    VITE_REVERB_PORT=$VITE_REVERB_PORT \
    VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME
RUN rm -f .env .env.local && npm run build

FROM nginx:1.27-alpine
COPY infrastructure/nginx/spa.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
EXPOSE 80
