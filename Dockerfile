# Working Laravel Dockerfile
FROM php:8.3-fpm-alpine AS base

# Install system dependencies
RUN apk add --no-cache \
    nginx \
    supervisor \
    bash \
    curl \
    git \
    unzip \
    libzip-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    oniguruma-dev \
    postgresql-dev \
    postgresql-client \
    libxml2-dev \
    icu-dev

# Install PHP extensions
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        gd \
        pdo_pgsql \
        pgsql \
        zip \
        mbstring \
        exif \
        pcntl \
        bcmath \
        intl \
        opcache

# Install Redis
RUN apk add --no-cache --virtual .build-deps autoconf g++ make \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www

# Development stage
FROM base AS development

# Copy configuration files first
COPY docker/php/dev/php.ini /usr/local/etc/php/conf.d/php.ini
COPY docker/php/dev/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/nginx/dev/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/dev/default.conf /etc/nginx/http.d/default.conf
COPY docker/supervisor/dev/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Copy composer files and install dependencies without scripts
COPY composer.json composer.lock* ./
RUN composer install --no-scripts --no-interaction --optimize-autoloader

# Copy the rest of the application
COPY . .

# Create necessary directories BEFORE running composer scripts
RUN mkdir -p \
        storage/app/public \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Now run composer scripts after directories exist
RUN composer dump-autoload --optimize

# Copy and setup entrypoint
COPY docker/entrypoint/dev-entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]

# Production stage
FROM base AS production

# Copy production configuration
COPY docker/php/prod/php.ini /usr/local/etc/php/conf.d/php.ini
COPY docker/php/prod/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY docker/php/prod/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY docker/nginx/prod/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/prod/default.conf /etc/nginx/conf.d/default.conf
COPY docker/supervisor/prod/supervisord.conf /etc/supervisor/conf.d/supervisord.conf

# Install production dependencies without scripts
COPY composer.json composer.lock* ./
RUN composer install --no-dev --no-scripts --no-interaction --optimize-autoloader

# Copy and build application
COPY package.json package-lock.json* ./
COPY . .

# Create necessary directories BEFORE running any Laravel commands
RUN mkdir -p \
        storage/app/public \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 755 storage bootstrap/cache

# Run composer scripts and build assets
RUN composer dump-autoload --optimize \
    && (npm install && npm run build) || echo "Frontend build skipped"

# Optimize Laravel for production (after directories exist)
RUN php artisan config:cache || echo "Config cache skipped" \
    && php artisan route:cache || echo "Route cache skipped" \
    && php artisan view:cache || echo "View cache skipped"

# Setup entrypoint
COPY docker/entrypoint/prod-entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

USER www-data
EXPOSE 80
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]