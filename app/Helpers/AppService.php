<?php

namespace App\Helpers;

use App\Models\Site;

/**
 * Manages the background process for a proxy (self-hosted) site.
 *
 * Deployable itself can't start long-running processes as the right user or
 * make them survive a crash - it runs as www-data. So this follows the same
 * pattern as vhosts/SSL: the web app writes a small manifest into a watched
 * directory, and a root systemd unit (deployable-service.path/service) picks it
 * up, renders a real systemd service with Restart=always, and keeps it running.
 *
 * The manifest is the only thing www-data writes. The actual unit file is
 * rendered by the root helper, which validates every field first.
 */
class AppService {
	public function __construct(private Site $site) {
	}

	public static function forSite(Site $site): AppService {
		return new AppService($site);
	}

	public function dir(): string {
		return rtrim((string) config("deployable.service_dir"), "/");
	}

	public function resultDir(): string {
		return rtrim((string) config("deployable.service_result_dir"), "/");
	}

	public function path(): string {
		return $this->dir() . "/" . $this->site->domain . ".json";
	}

	public function resultPath(): string {
		return $this->resultDir() . "/" . $this->site->domain . ".json";
	}

	public function unitName(): string {
		return "deployable-app-" . $this->site->domain . ".service";
	}

	/**
	 * Write or remove the manifest so it matches the site's current settings.
	 *
	 * @return array{success: bool, output: string}
	 */
	public function sync(): array {
		if (!$this->site->isProxy() || trim((string) $this->site->start_command) === "") {
			return $this->remove();
		}

		if (!is_dir($this->dir())) {
			return [
				"success" => false,
				"output" => "There's no {$this->dir()} directory for service manifests. Run " .
					config("deployable.install_script") . " on the server first.",
			];
		}

		$manifest = [
			"domain" => $this->site->domain,
			"port" => (int) $this->site->proxy_port,
			"cwd" => $this->cwd(),
			"command" => (string) $this->site->start_command,
			"user" => $this->user(),
			"enabled" => (bool) $this->site->enabled,
			"restart" => $this->restartToken(),
		];

		if (!$this->put($this->path(), json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n")) {
			return ["success" => false, "output" => "Couldn't write {$this->path()}."];
		}

		return $this->applied("Wrote the app service manifest for {$this->site->domain}.");
	}

	/**
	 * Remove the manifest so the root helper stops/disables the service.
	 *
	 * @return array{success: bool, output: string}
	 */
	public function remove(): array {
		$path = $this->path();

		if (!is_file($path)) {
			return ["success" => true, "output" => "No app service manifest to remove."];
		}

		if (!@unlink($path)) {
			return ["success" => false, "output" => "Couldn't remove {$path}."];
		}

		return $this->applied("Removed the app service manifest for {$this->site->domain}.");
	}

	/**
	 * Ask the watcher to restart the app by bumping the manifest's restart token.
	 *
	 * @return array{success: bool, output: string}
	 */
	public function restart(): array {
		if (!$this->site->hasManagedService()) {
			return [
				"success" => false,
				"output" => "This site doesn't have a managed app service (it needs to be a proxy site with a start command).",
			];
		}

		$path = $this->path();
		if (!is_file($path)) {
			// No manifest yet - write one.
			return $this->sync();
		}

		$data = json_decode((string) @file_get_contents($path), true);
		if (!is_array($data)) {
			$data = [];
		}
		$data["restart"] = (string) microtime(true);
		$data["enabled"] = (bool) $this->site->enabled;

		if (!$this->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n")) {
			return ["success" => false, "output" => "Couldn't update {$path} to trigger a restart."];
		}

		return $this->applied("Asked the server to restart {$this->site->domain}.");
	}

	/**
	 * The last result the root helper wrote for this service.
	 *
	 * @return array<string, mixed>|null
	 */
	public function status(): array|null {
		$path = $this->resultPath();
		if (!is_file($path)) {
			return null;
		}

		$data = json_decode((string) @file_get_contents($path), true);
		return is_array($data) ? $data : null;
	}

	private function cwd(): string {
		$hook = $this->site->hook;
		$dir = $hook ? trim((string) $hook->directory) : "";
		return $dir !== "" ? $dir : $this->site->document_root;
	}

	private function user(): string {
		$user = trim((string) $this->site->run_user);
		return $user !== "" ? $user : "www-data";
	}

	private function restartToken(): string {
		// Preserve an existing token on normal saves so a save doesn't
		// force-restart unless the manifest actually changed in meaning;
		// but we include it so the manifest is explicit.
		$existing = $this->status();
		// Not using result token; keep a stable token derived from nothing.
		// Restart button bumps it explicitly.
		$path = $this->path();
		if (is_file($path)) {
			$data = json_decode((string) @file_get_contents($path), true);
			if (is_array($data) && isset($data["restart"])) {
				return (string) $data["restart"];
			}
		}
		return "0";
	}

	/**
	 * Give the path unit a moment to react, then report what it recorded.
	 *
	 * @return array{success: bool, output: string}
	 */
	private function applied(string $message, int $seconds = 3): array {
		$status = $this->wait($seconds);

		if ($status === null) {
			return [
				"success" => true,
				"output" => $message . "\n\nThe service watcher hasn't reported back yet. " .
					"If this is the first time, make sure deployable-service is installed (run server/install.sh once as root).",
			];
		}

		$ok = (bool) ($status["ok"] ?? false);
		$detail = (string) ($status["message"] ?? "");

		return [
			"success" => $ok,
			"output" => $message . "\n\n" . ($detail !== "" ? $detail : ($ok ? "Service applied." : "Service watcher reported a problem.")),
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function wait(int $seconds): array|null {
		$deadline = time() + $seconds;
		$before = $this->status();
		$beforeAt = is_array($before) ? (string) ($before["at"] ?? "") : "";

		do {
			$current = $this->status();
			$currentAt = is_array($current) ? (string) ($current["at"] ?? "") : "";
			if (is_array($current) && $currentAt !== "" && $currentAt !== $beforeAt) {
				return $current;
			}
			// also accept a result that exists even if unchanged? only if it exists now and didn't before
			if (is_array($current) && $before === null) {
				return $current;
			}
			if (time() < $deadline) {
				usleep(300000);
			}
		} while (time() < $deadline);

		return $this->status();
	}

	private function put(string $path, string $contents): bool {
		$temp = $path . ".tmp";

		if (@file_put_contents($temp, $contents) === false) {
			@unlink($temp);
			return false;
		}

		@chmod($temp, 0644);

		if (!@rename($temp, $path)) {
			@unlink($temp);
			return false;
		}

		return true;
	}
}
