#!/bin/bash
set -e

echo "🚀 Starting Laravel Production Environment..."

# Create necessary directories
mkdir -p /var/log/supervisor /var/log/nginx /run/php /var/lib/php/sessions

# Wait for database
echo "⏳ Waiting for database..."
until pg_isready -h postgres -p 5432 -U root > /dev/null 2>&1; do
    sleep 2
done
echo "✅ Database is ready!"

# Wait for Redis
# echo "⏳ Waiting for Redis..."
# until redis-cli -h redis ping > /dev/null 2>&1; do
#     sleep 2
# done
# echo "✅ Redis is ready!"

# Run migrations
php artisan migrate --force || echo "Migration failed"

# Set permissions
chown -R www-data:www-data storage bootstrap/cache
chmod -R 755 storage bootstrap/cache

echo "🎉 Starting production services..."
exec "$@"
