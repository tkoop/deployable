# Managed by Deployable for {{ $site->domain }}.
# Saving the site in Deployable rewrites this file, so edit it there instead.
#
@if ($site->type === 'proxy')
# Reverse proxy to a self-hosted app at http://{{ $proxyTarget }}.
@elseif ($site->type === 'php')
# {{ "A .htaccess in " . $site->document_root . " applies to every request." }}
@else
# {{ "This is a static site, so .htaccess files here are ignored." }}
@endif
@php($canonicalHost = preg_quote($site->domain, '/'))
@php($hasAliases = count($site->allHosts()) > 1)

<VirtualHost *:80>
    ServerName {{ $site->domain }}
@if ($hasAliases)
    ServerAlias {{ implode(' ', array_slice($site->allHosts(), 1)) }}
@endif
    DocumentRoot "{{ $site->document_root }}"

@if ($site->type !== 'proxy' || $sslActive)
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
@if ($site->type === 'proxy' && !$sslActive)
    ProxyPreserveHost On
    ProxyRequests Off
    ProxyPass "/.well-known/acme-challenge/" "!"
    RewriteEngine on
@if ($hasAliases)
    # Alias domains forward to the main domain.
    RewriteCond %{HTTP_HOST} !^{{ $canonicalHost }}$ [NC]
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ http://{{ $site->domain }}%{REQUEST_URI} [L,R=301]
@endif
    RewriteCond %{HTTP:Upgrade} websocket [NC]
    RewriteCond %{HTTP:Connection} upgrade [NC]
    RewriteRule ^/?(.*) "ws://{{ $proxyTarget }}/$1" [P,L]
    ProxyPass / http://{{ $proxyTarget }}/
    ProxyPassReverse / http://{{ $proxyTarget }}/

@endif
    ErrorLog ${APACHE_LOG_DIR}/{{ $site->domain }}_error.log
    CustomLog ${APACHE_LOG_DIR}/{{ $site->domain }}_access.log combined
@if ($sslActive)

    # The certificate is already in place by the time this redirect appears,
    # so it can never point at an https vhost that isn't there.
    RewriteEngine on
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ https://{{ $site->domain }}%{REQUEST_URI} [L,R=301]
@elseif ($hasAliases && $site->type !== 'proxy')

    # Alias domains forward to the main domain.
    RewriteEngine on
    RewriteCond %{HTTP_HOST} !^{{ $canonicalHost }}$ [NC]
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^ http://{{ $site->domain }}%{REQUEST_URI} [L,R=301]
@endif
</VirtualHost>
