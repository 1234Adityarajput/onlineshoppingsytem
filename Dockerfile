FROM php:8.2-apache

# Enable Apache mod_rewrite and suppress ServerName warning
RUN a2enmod rewrite \
    && echo "ServerName localhost" >> /etc/apache2/apache2.conf

# Suppress noisy legacy PHP warnings/deprecations in production HTML output
RUN { \
      echo "display_errors = Off"; \
      echo "log_errors = On"; \
      echo "error_reporting = E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE"; \
      echo "output_buffering = 4096"; \
    } > /usr/local/etc/php/conf.d/production.ini

WORKDIR /var/www/html

# Copy application files
COPY alphaware_2/alphaware/ /var/www/html/

# Ensure upload directory is writable by Apache
RUN mkdir -p /var/www/html/photo \
    && chown -R www-data:www-data /var/www/html/photo

# Copy entrypoint to bind Apache to Render's dynamic $PORT
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN sed -i 's/\r$//' /usr/local/bin/docker-entrypoint.sh \
    && chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 10000

ENTRYPOINT ["docker-entrypoint.sh"]
