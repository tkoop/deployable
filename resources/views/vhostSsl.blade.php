# Managed by Deployable for {{ $site->domain }}.
# Saving the site in Deployable rewrites this file, so edit it there instead.
@php($canonicalHost = preg_quote($site->domain, '/'))
@php($hasAliases = count($site->allHosts()) > 1)

<IfModule mod_ssl.c>
<VirtualHost *:443>
    ServerName {{ $site->domain }}
@if ($hasAliases)
    ServerAlias {{ implode(' ', array_slice($site->allHosts(), 1)) }}
@endif
    DocumentRoot "{{ $site->document_root }}"

@if ($site->type !== 'proxy')
    <Directory "{{ $site->document_root }}">
        Options {{ $site->type === 'php' ? 'FollowSymLinks' : '-Indexes +FollowSymLinks' }}
        AllowOverride {{ $site->type === 'php' ? 'All' : 'None' }}
        Require all granted
    </Directory>
@endif

@if ($socket !== null)
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:{{ $socket }}|fcgi://localhost"
    </FilesMatch>

@endif
@if ($site->type === 'proxy')
    ProxyPreserveHost On
    ProxyRequests Off
    ProxyPass "/.well-known/acme-challenge/" "!"
    RewriteEngine on
@if ($hasAliases)
    # Alias domains forward to the main domain.
    RewriteCond %{HTTP_HOST} !^{{ $canonicalHost }}$ [NC]
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://{{ $site->domain }}%{REQUEST_URI} [L,R=301]
@endif
    RewriteCond %{HTTP:Upgrade} websocket [NC]
    RewriteCond %{HTTP:Connection} upgrade [NC]
    RewriteRule ^/?(.*) "ws://{{ $proxyTarget }}/$1" [P,L]
    ProxyPass / http://{{ $proxyTarget }}/
    ProxyPassReverse / http://{{ $proxyTarget }}/

@elseif ($hasAliases)

    # Alias domains forward to the main domain.
    RewriteEngine on
    RewriteCond %{HTTP_HOST} !^{{ $canonicalHost }}$ [NC]
    RewriteRule ^ https://{{ $site->domain }}%{REQUEST_URI} [L,R=301]
@endif
    SSLEngine on

    ErrorLog ${APACHE_LOG_DIR}/{{ $site->domain }}_ssl_error.log
    CustomLog ${APACHE_LOG_DIR}/{{ $site->domain }}_ssl_access.log combined

    SSLCertificateFile {{ config('deployable.letsencrypt_dir') }}/live/{{ $site->domain }}/fullchain.pem
    SSLCertificateKeyFile {{ config('deployable.letsencrypt_dir') }}/live/{{ $site->domain }}/privkey.pem
@if (is_file($optionsSsl))
    Include {{ $optionsSsl }}
@endif
</VirtualHost>
</IfModule>
