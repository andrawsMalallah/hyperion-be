# Keep the December 2026 PHP security fixes explicit in production builds.
FROM php:8.4.29-fpm-alpine

# Install system dependencies
RUN apk add --no-cache \
    nginx \
    supervisor \
    curl \
    libpng-dev \
    libxml2-dev \
    zip \
    unzip \
    git \
    postgresql-dev \
    oniguruma-dev

# Install PHP extensions
RUN docker-php-ext-install pdo pdo_pgsql mbstring xml bcmath gd

# Composer, held to major version 2 so a rebuild can't jump to a new one
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# PHP's recommended production settings (the image ships without a php.ini)
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

# More PHP workers than the image's default; named to load after its own files
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-hyperion.conf

# Send Laravel's log to the container output, where Render collects it. A
# LOG_CHANNEL set in the Render dashboard still takes precedence.
ENV LOG_CHANNEL=stderr

# Set working directory
WORKDIR /var/www/html

# Copy project files
COPY . .

# Install composer dependencies
RUN composer install --no-interaction --no-dev --optimize-autoloader

# Set permissions for storage and bootstrap/cache
RUN chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

# Copy Nginx and Supervisor configurations
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Expose port (Render sets PORT environment variable, which Nginx will listen on)
EXPOSE 80

# Run entrypoint script
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
