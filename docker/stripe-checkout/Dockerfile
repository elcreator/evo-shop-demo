# Local Stripe Checkout mock (server.php): a pay page for Checkout Sessions created on stripe-mock.
FROM php:8.4-cli-alpine
COPY server.php /app/server.php
WORKDIR /app
# Several workers: the pay page stays responsive while a refund's webhooks are being posted.
ENV PHP_CLI_SERVER_WORKERS=4
EXPOSE 8080
CMD ["php", "-S", "0.0.0.0:8080", "/app/server.php"]
