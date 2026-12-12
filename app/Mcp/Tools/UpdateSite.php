<?php

namespace App\Mcp\Tools;

use App\Helpers\SiteValidation;
use App\Mcp\Exceptions\ToolException;
use App\Mcp\Support\Sites;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Description('Change a site. Only the fields you pass are touched. Saving rewrites the Apache config from Deployable\'s template, so anything hand-edited in the vhost file is replaced.')]
#[IsIdempotent]
class UpdateSite extends BaseTool {
	protected function run(Request $request): Response|ResponseFactory {
		$hook = Sites::resolveHook($request);
		$site = Sites::require($hook);

		$validated = $request->validate(
			SiteValidation::rules($site->id),
			SiteValidation::messages()
		);

		$site->fill($validated);

		if ($request->has("aliases")) {
			$site->aliases = array_values(array_filter(
				SiteValidation::normalizeAliases($request->get("aliases")),
				fn ($alias) => strtolower($alias) !== strtolower((string) $site->domain)
			));
		}

		if ($request->has("enabled")) {
			$site->enabled = (bool) $request->get("enabled");
		}

		if (is_string($site->start_command)) {
			$site->start_command = trim($site->start_command);
		}
		if (is_string($site->run_user)) {
			$site->run_user = trim($site->run_user);
		}

		if ($site->type !== "proxy") {
			$site->proxy_port = null;
			$site->start_command = null;
			$site->run_user = null;
		}
		if ($site->type !== "php") {
			$site->php_version = "";
		}

		$problems = Sites::problems($site);

		if ($problems) {
			throw new ToolException(
				"The site was not saved; the server is not ready for it:\n\n" .
				implode("\n\n", $problems)
			);
		}

		$site->save();

		$write = $site->apache()->write();
		$service = $site->service()->sync();
		$write["output"] .= "\n\n" . $service["output"];
		$write["success"] = $write["success"] && $service["success"];

		if ($site->sslActive() && count($site->aliases ?? []) > 0) {
			$write["output"] .= "\n\nNote: HTTPS is active. If you added or changed aliases, request the certificate again so it covers: " . implode(", ", $site->allHosts()) . ".";
		}

		return Response::structured([
			"updated" => true,
			"accepted" => $write["success"],
			"site" => Sites::detail($site),
			"output" => $write["output"],
			"problems" => Sites::problems($site),
		]);
	}

	public function schema(JsonSchema $schema): array {
		return [
			"hook_id" => $schema->integer()
				->description('The hook whose site to update. Required.'),
			"slug" => $schema->string()
				->description('Hook slug as an alternative to hook_id.'),
			"domain" => $schema->string()
				->description('The primary domain.'),
			"aliases" => $schema->string()
				->description('Additional host names (domains or subdomains), one per line or comma-separated. Each alias is permanently redirected (301) to the main domain. Replaces the current list.'),
			"document_root" => $schema->string()
				->description('Absolute path Apache serves.'),
			"type" => $schema->string()
				->description('php, static, or proxy. Use proxy for a self-hosted app on a local port.'),
			"php_version" => $schema->string()
				->description('PHP version, e.g. 8.3. Required when type is php.'),
			"proxy_port" => $schema->integer()
				->description('Local port the app listens on (e.g. 3000). Required when type is proxy.'),
			"run_user" => $schema->string()
				->description('Linux user the proxy app runs as (default www-data).'),
			"start_command" => $schema->string()
				->description('Command that starts the proxy app, run in the hook project directory. Deployable keeps it running as a systemd service (Restart=always). PORT is set to proxy_port.'),
			"enabled" => $schema->boolean()
				->description('Whether the site is enabled (served).'),
			"ssl_email" => $schema->string()
				->description('Email for Let\'s Encrypt expiry warnings.'),
		];
	}

	public function outputSchema(JsonSchema $schema): array {
		return [
			"updated" => $schema->boolean()->required(),
			"accepted" => $schema->boolean()->required(),
			"site" => $schema->object()->required(),
			"output" => $schema->string()->required(),
			"problems" => $schema->array()->required(),
		];
	}
}
