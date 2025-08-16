#!/bin/bash
set -e

echo "🚀 Starting Laravel Development Environment..."

# Create necessary directories
mkdir -p /var/log/supervisor /var/log/nginx /run/php /var/lib/php/sessions

# Wait for database only (skip Redis for now)
echo "⏳ Waiting for database..."
until pg_isready -h postgres -p 5432 -U postgres > /dev/null 2>&1; do
    echo "Database is unavailable - sleeping"
    sleep 2
done
echo "✅ Database is ready!"

# Skip Redis wait - let Laravel handle it
echo "⏭️ Skipping Redis wait - Laravel will handle connection when needed"

# Setup Laravel application
if [ ! -f .env ]; then
    echo "📄 Creating .env file..."
    cp .env.example .env || echo "No .env.example found"
fi

# Ensure storage directories exist with proper permissions
echo "📁 Setting up storage directories..."
mkdir -p storage/framework/{cache,sessions,views} storage/logs bootstrap/cache
chown -R www-data:www-data storage bootstrap/cache
chmod -R 775 storage bootstrap/cache

# Generate application key if needed
if grep -q "APP_KEY=$" .env 2>/dev/null || [ -z "$APP_KEY" ]; then
    echo "🔑 Generating application key..."
    php artisan key:generate --force || echo "Could not generate key"
fi

# Run composer scripts now that everything is set up
echo "📦 Running composer post-install scripts..."
composer dump-autoload --optimize || echo "Composer dump-autoload completed with warnings"

# Run Laravel package discovery
echo "🔍 Discovering Laravel packages..."
php artisan package:discover --ansi || echo "Package discovery completed with warnings"

# Create storage link
echo "🔗 Creating storage link..."
php artisan storage:link --force || echo "Storage link already exists"

# Run database migrations
echo "🗄️ Running database migrations..."
php artisan migrate --force || echo "Migration failed - continuing anyway"

# Clear and optimize for development (avoid Redis-dependent commands)
echo "🧹 Clearing cache (avoiding Redis)..."
php artisan config:clear || true
php artisan route:clear || true
php artisan view:clear || true
# Skip cache:clear if it depends on Redis
php artisan cache:clear || echo "Cache clear skipped (Redis may not be ready)"

echo "🎉 Starting services..."
exec "$@"