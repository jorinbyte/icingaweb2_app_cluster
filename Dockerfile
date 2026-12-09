FROM icinga/icingaweb2:latest

USER root

# Tune Apache MPM prefork for minimal memory footprint in local test environments
RUN printf '<IfModule mpm_prefork_module>\n\
    StartServers 1\n\
    MinSpareServers 1\n\
    MaxSpareServers 2\n\
    MaxRequestWorkers 8\n\
    MaxConnectionsPerChild 200\n\
</IfModule>\n' > /etc/apache2/conf-enabled/ac-lowmem.conf

# Bake the App Clusters module into Icinga Web 2's modules directory
COPY --chown=www-data:www-data module.info configuration.php /usr/share/icingaweb2/modules/appclusters/
COPY --chown=www-data:www-data application /usr/share/icingaweb2/modules/appclusters/application
COPY --chown=www-data:www-data library /usr/share/icingaweb2/modules/appclusters/library
COPY --chown=www-data:www-data public /usr/share/icingaweb2/modules/appclusters/public
COPY --chown=www-data:www-data doc /usr/share/icingaweb2/modules/appclusters/doc

USER www-data
