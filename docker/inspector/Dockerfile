# The official MCP Inspector web UI (v2), pinned. It runs in the evo container's network namespace
# (compose.yaml), so http://localhost:<shop port>/mcp/content is the same URL inside and outside.
FROM node:24-slim
ARG INSPECTOR_VERSION=2.17.0
RUN npm install -g --no-fund --no-audit "@modelcontextprotocol/inspector@${INSPECTOR_VERSION}" \
    && mkdir -p /home/node/.mcp-inspector && chown -R node:node /home/node
USER node
ENV HOME=/home/node MCP_AUTO_OPEN_ENABLED=false HOST=0.0.0.0 DANGEROUSLY_BIND_ALL_INTERFACES=true
# The API token comes from a compose secret; the server catalogue (mcp.json) is written by the seed.
CMD ["sh", "-c", "export MCP_INSPECTOR_API_TOKEN=\"$(cat /run/secrets/inspector_token)\"; exec mcp-inspector --web"]
