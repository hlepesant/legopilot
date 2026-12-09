FROM node:22-alpine

WORKDIR /app

# Dependencies are installed in the image. docker compose keeps
# /app/node_modules in a named volume so the source bind mount does
# not hide them.
COPY package.json package-lock.json ./
RUN npm ci

COPY . .

EXPOSE 5173

CMD ["npm", "run", "dev", "--", "--host", "0.0.0.0", "--port", "5173"]
