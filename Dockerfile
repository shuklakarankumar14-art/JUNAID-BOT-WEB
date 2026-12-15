FROM php:8.3-apache
ENV PORT=10000
RUN a2enmod rewrite headers \
 && printf 'display_errors=Off\nlog_errors=On\nerror_log=/dev/stderr\nmemory_limit=128M\n' > /usr/local/etc/php/conf.d/app.ini
COPY index.php user.html admin.html /var/www/html/
RUN printf '<Directory /var/www/html>\nAllowOverride None\nCGIPassAuth On\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\nRewriteEngine On\nRewriteCond %%{REQUEST_FILENAME} !-f\nRewriteRule ^ /index.php [L]\n</Directory>\n' > /etc/apache2/conf-enabled/app.conf
CMD sed -i "s/^Listen .*/Listen $PORT/" /etc/apache2/ports.conf && sed -i "s/:80>/:$PORT>/" /etc/apache2/sites-available/000-default.conf && apache2-foreground
