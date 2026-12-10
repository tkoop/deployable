<?php

namespace App\Helpers;

/**
 * What counts as a domain, and the validation rules that depend on it.
 *
 * Shared by the web form, the MCP tools and the server-side checks, because a
 * domain that's legal in one place and not the other is a site that half
 * works. The pattern is deliberately narrow: lowercase hostnames only, at
 * least two labels, no leading or trailing hyphen - which also means the name
 * is safe to use as a filename in the drop-in directory.
 */
class SiteValidation {
	public const DOMAIN_PATTERN = '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/';

	public static function isDomain(string $domain): bool {
		return preg_match(self::DOMAIN_PATTERN, $domain) === 1;
	}

	/**
	 * @param int|null $exceptSiteId the site being updated, so its own domain
	 *                               doesn't collide with itself
	 * @return array<string, array<int, string>>
	 */
	public static function rules(int|null $exceptSiteId = null): array {
		$domain = ["required", "max:255", "regex:" . self::DOMAIN_PATTERN];
		$domain[] = $exceptSiteId === null
			? "unique:sites,domain"
			: "unique:sites,domain,{$exceptSiteId}";

		return [
			"domain" => $domain,
			"aliases" => ["nullable", "string"],
			"document_root" => ["required", "max:255", "starts_with:/"],
			"type" => ["required", "in:php,static,proxy"],
			"php_version" => ["required_if:type,php", "max:16"],
			"proxy_port" => ["nullable", "required_if:type,proxy", "integer", "min:1", "max:65535"],
			"run_user" => ["nullable", "max:64", "regex:/^[a-z_][a-z0-9_-]*\\$?$/"],
			"start_command" => ["nullable", "required_if:type,proxy", "string", "max:4000"],
			"ssl_email" => ["nullable", "email", "max:255"],
		];
	}

	/**
	 * Turn whatever the form sent (textarea lines, commas, spaces) into a
	 * clean list of domain strings.
	 *
	 * @return array<int, string>
	 */
	public static function normalizeAliases(mixed $input): array {
		if (is_array($input)) {
			$parts = $input;
		} else {
			$parts = preg_split('/[\s,]+/', (string) $input) ?: [];
		}

		$aliases = [];

		foreach ($parts as $part) {
			$part = strtolower(trim((string) $part));

			if ($part === "" || !self::isDomain($part)) {
				continue;
			}

			if (!in_array($part, $aliases, true)) {
				$aliases[] = $part;
			}
		}

		return $aliases;
	}

	/**
	 * @return array<string, string>
	 */
	public static function messages(): array {
		return [
			"domain.regex" => "That isn't a domain name. Use lowercase letters, digits, dots and hyphens, " .
				"like example.com or bible.timkoop.com.",
			"domain.unique" => "Deployable already serves that domain for another hook. " .
				"Two hooks can't share one name.",
			"document_root.starts_with" => "The document root must be a full path, like /var/www/example/public.",
			"type.in" => "Type must be PHP, static, or a reverse proxy.",
			"php_version.required_if" => "Pick the PHP version this site should run on.",
			"proxy_port.required_if" => "Enter the local port the app listens on (for example 3000).",
			"proxy_port.integer" => "The port must be a whole number.",
			"proxy_port.min" => "The port must be between 1 and 65535.",
			"proxy_port.max" => "The port must be between 1 and 65535.",
			"run_user.regex" => "The run user must be a plain Linux user name (letters, digits, '_' or '-').",
			"start_command.required_if" => "Enter the command that starts the app (so Deployable can keep it running).",
			"ssl_email.email" => "Let's Encrypt needs a reachable email address for expiry warnings.",
		];
	}
}