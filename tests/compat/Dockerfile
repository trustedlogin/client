FROM php:5.6-apache
RUN docker-php-ext-install mysqli \
	&& printf 'display_errors=0\nlog_errors=1\nerror_log=/tmp/php-errors.log\nerror_reporting=E_ALL & ~E_DEPRECATED & ~E_STRICT\ndate.timezone=UTC\nsendmail_path=/bin/true\n' > /usr/local/etc/php/conf.d/compat.ini
