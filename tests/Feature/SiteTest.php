<?php

namespace Tests\Feature;

use App\Models\Hook;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteTest extends TestCase {
	use RefreshDatabase;

	public function test_a_site_exposes_both_vhost_paths(): void {
		$hook = Hook::create([
			"name" => "Example",
			"slug" => "example",
			"script" => "echo hi",
			"directory" => "/var/www/example",
		]);

		$site = Site::create([
			"hook_id" => $hook->id,
			"domain" => "example.com",
			"document_root" => "/var/www/example/public",
			"type" => "php",
			"php_version" => "8.3",
			"ssl_state" => "none",
		]);

		// Both paths must exist: the page renders a checklist that calls
		// $site->sslVhostPath() and $site->vhostPath(), and a missing
		// method here is a 500 on /hook/{id}/site.
		$this->assertStringEndsWith("example.com.conf", $site->vhostPath());
		$this->assertStringEndsWith("example.com-le-ssl.conf", $site->sslVhostPath());
	}

	public function test_all_hosts_includes_aliases(): void {
		$hook = Hook::create([
			"name" => "Example",
			"slug" => "example",
			"script" => "echo hi",
			"directory" => "/var/www/example",
		]);

		$site = Site::create([
			"hook_id" => $hook->id,
			"domain" => "example.com",
			"aliases" => ["www.example.com", "blog.example.com"],
			"document_root" => "/var/www/example/public",
			"type" => "php",
			"php_version" => "8.3",
			"ssl_state" => "none",
		]);

		$this->assertSame(
			["example.com", "www.example.com", "blog.example.com"],
			$site->allHosts()
		);
	}

	public function test_aliases_are_deduplicated_and_validated(): void {
		$this->assertSame(
			["a.example.com", "b.example.com"],
			\App\Helpers\SiteValidation::normalizeAliases("a.example.com\na.example.com, b.example.com\nnot-a-domain")
		);
	}

	public function test_the_site_page_renders(): void {
		$hook = Hook::create([
			"name" => "Example",
			"slug" => "example",
			"script" => "echo hi",
			"directory" => "/var/www/example",
		]);

		$this->actingAs(\App\Models\User::create(["name" => "Admin"]))
			->get("/hook/{$hook->id}/site")
			->assertOk();
	}

	public function test_http_vhost_redirects_aliases_to_main_domain(): void {
		$site = $this->makeSite([
			"domain" => "example.com",
			"aliases" => ["www.example.com", "old.example.com"],
			"type" => "static",
			"ssl_state" => "none",
		]);

		$html = view("vhost", [
			"site" => $site,
			"socket" => null,
			"proxyTarget" => "127.0.0.1:3000",
			"sslActive" => false,
			"optionsSsl" => "/etc/letsencrypt/options-ssl-apache.conf",
		])->render();

		$this->assertStringContainsString("ServerName example.com", $html);
		$this->assertStringContainsString("ServerAlias www.example.com old.example.com", $html);
		$this->assertStringContainsString("RewriteCond %{HTTP_HOST} !^example\\.com$ [NC]", $html);
		$this->assertStringContainsString("RewriteRule ^ http://example.com%{REQUEST_URI} [L,R=301]", $html);
	}

	public function test_ssl_vhost_redirects_aliases_to_main_domain(): void {
		$site = $this->makeSite([
			"domain" => "example.com",
			"aliases" => ["www.example.com"],
			"type" => "php",
			"php_version" => "8.3",
			"ssl_state" => "active",
		]);

		$http = view("vhost", [
			"site" => $site,
			"socket" => "/run/php/php8.3-fpm.sock",
			"proxyTarget" => "127.0.0.1:3000",
			"sslActive" => true,
			"optionsSsl" => "/etc/letsencrypt/options-ssl-apache.conf",
		])->render();

		// Port 80 should redirect everything (including aliases) to canonical https.
		$this->assertStringContainsString("RewriteRule ^ https://example.com%{REQUEST_URI} [L,R=301]", $http);
		$this->assertStringNotContainsString("https://%{HTTP_HOST}%{REQUEST_URI}", $http);

		$https = view("vhostSsl", [
			"site" => $site,
			"socket" => "/run/php/php8.3-fpm.sock",
			"proxyTarget" => "127.0.0.1:3000",
			"optionsSsl" => "/etc/letsencrypt/options-ssl-apache.conf",
		])->render();

		$this->assertStringContainsString("ServerAlias www.example.com", $https);
		$this->assertStringContainsString("RewriteCond %{HTTP_HOST} !^example\\.com$ [NC]", $https);
		$this->assertStringContainsString("RewriteRule ^ https://example.com%{REQUEST_URI} [L,R=301]", $https);
	}

	public function test_proxy_vhost_redirects_aliases_before_proxying(): void {
		$site = $this->makeSite([
			"domain" => "app.example.com",
			"aliases" => ["www.app.example.com"],
			"type" => "proxy",
			"proxy_port" => 3000,
			"ssl_state" => "none",
		]);

		$html = view("vhost", [
			"site" => $site,
			"socket" => null,
			"proxyTarget" => "127.0.0.1:3000",
			"sslActive" => false,
			"optionsSsl" => "/etc/letsencrypt/options-ssl-apache.conf",
		])->render();

		$this->assertStringContainsString("ServerAlias www.app.example.com", $html);
		$this->assertStringContainsString("RewriteRule ^ http://app.example.com%{REQUEST_URI} [L,R=301]", $html);
		$this->assertStringContainsString("ProxyPass / http://127.0.0.1:3000/", $html);
		$this->assertLessThan(
			strpos($html, "ProxyPass / http://127.0.0.1:3000/"),
			strpos($html, "RewriteRule ^ http://app.example.com%{REQUEST_URI} [L,R=301]")
		);
	}

	public function test_alias_conflict_with_other_site_domain_is_detected(): void {
		$hookA = Hook::create(["name" => "A", "slug" => "a", "script" => "echo hi", "directory" => "/var/www/a"]);
		$hookB = Hook::create(["name" => "B", "slug" => "b", "script" => "echo hi", "directory" => "/var/www/b"]);

		Site::create([
			"hook_id" => $hookA->id,
			"domain" => "a.example.com",
			"document_root" => "/var/www/a/public",
			"type" => "static",
			"php_version" => "",
			"ssl_state" => "none",
		]);

		$siteB = new Site([
			"hook_id" => $hookB->id,
			"domain" => "b.example.com",
			"aliases" => ["a.example.com"],
			"document_root" => "/var/www/b/public",
			"type" => "static",
			"php_version" => "",
			"ssl_state" => "none",
		]);

		$checks = $siteB->preflight();
		$domainCheck = collect($checks)->first(fn ($c) => $c->id === "domain_free");

		$this->assertNotNull($domainCheck);
		$this->assertFalse($domainCheck->ok);
		$this->assertStringContainsString("already the main domain of another site", $domainCheck->problem);
	}

	public function test_alias_conflict_with_other_site_alias_is_detected(): void {
		$hookA = Hook::create(["name" => "A", "slug" => "a2", "script" => "echo hi", "directory" => "/var/www/a2"]);
		$hookB = Hook::create(["name" => "B", "slug" => "b2", "script" => "echo hi", "directory" => "/var/www/b2"]);

		Site::create([
			"hook_id" => $hookA->id,
			"domain" => "a.example.com",
			"aliases" => ["www.example.com"],
			"document_root" => "/var/www/a2/public",
			"type" => "static",
			"php_version" => "",
			"ssl_state" => "none",
		]);

		$siteB = new Site([
			"hook_id" => $hookB->id,
			"domain" => "b.example.com",
			"aliases" => ["www.example.com"],
			"document_root" => "/var/www/b2/public",
			"type" => "static",
			"php_version" => "",
			"ssl_state" => "none",
		]);

		$checks = $siteB->preflight();
		$domainCheck = collect($checks)->first(fn ($c) => $c->id === "domain_free");

		$this->assertNotNull($domainCheck);
		$this->assertFalse($domainCheck->ok);
		$this->assertStringContainsString("already an alias of a.example.com", $domainCheck->problem);
	}

	private function makeSite(array $attrs): Site {
		static $n = 0;
		$n++;
		$hook = Hook::create([
			"name" => "Hook $n",
			"slug" => "hook-$n",
			"script" => "echo hi",
			"directory" => "/var/www/hook-$n",
		]);

		return new Site(array_merge([
			"hook_id" => $hook->id,
			"document_root" => "/var/www/hook-$n/public",
			"type" => "static",
			"php_version" => "",
			"ssl_state" => "none",
		], $attrs));
	}
}