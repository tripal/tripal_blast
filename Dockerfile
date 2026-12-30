ARG drupalversion='dev-main'
ARG phpversion='8.5'
ARG pgsqlversion='18'
ARG buildplatform='linux/amd64'
FROM --platform=${buildplatform} tripalproject/tripaldocker:drupal${drupalversion}-php${phpversion}-pgsql${pgsqlversion}

## Redefine the global args so that they are within the build scope.
ARG drupalversion

LABEL org.opencontainers.image.source='https://github.com/tripal/tripal_blast'
LABEL org.opencontainers.image.description='Provides a demonstration of the Tripal BLAST module installed in the most recent version of Tripal 4'
LABEL org.opencontainers.image.licenses='GPL-3.0-or-later'

COPY . /var/www/drupal/web/modules/contrib/tripal_blast

WORKDIR /var/www/drupal

## Set correct config based on versions.
RUN cd web/modules/contrib/tripal_blast \
  && rm -f ./phpunit.xml \
  && bash /var/www/drupal/web/modules/contrib/tripal/set_phpunit_config.sh

## Install latest version of NCBI Blast+.
RUN cd / \
  && version=$(wget -qO- https://ftp.ncbi.nlm.nih.gov/blast/executables/blast+/VERSION) \
  && wget --no-verbose https://ftp.ncbi.nlm.nih.gov/blast/executables/blast+/LATEST/ncbi-blast-${version}+-x64-linux.tar.gz \
  && tar xzf ncbi-blast-${version}+-x64-linux.tar.gz \
  && cp ncbi-blast-${version}+/bin/* /usr/local/bin

## Enable module
RUN service postgresql start \
  && case "$drupalversion" in \
    11.4*) \
      drush en tripal_blast --yes ;; \
    *) \
     /var/www/drupal/vendor/bin/dr en tripal_blast --no-interaction ;; \
  esac \
  && service postgresql stop

## Set files directory permissions
RUN chown -R www-data:www-data /var/www/drupal \
  && chmod 775 -R /var/www/drupal/web/sites/default/files \
  && usermod -g www-data root
