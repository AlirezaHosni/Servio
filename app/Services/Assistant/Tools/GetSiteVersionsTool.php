<?php

namespace App\Services\Assistant\Tools;

use App\Models\Site;
use App\Models\User;
use App\Services\Sites\SiteVersions;
use Illuminate\Support\Facades\Validator;

/**
 * Extra 1: which Laravel and PHP a site runs, read from the server now.
 *
 * Read-only, so no approval, even though it connects to the server: it runs one fixed command
 * written in our code (read composer.lock, composer.json, and PHP's version). Claude chooses
 * only WHICH site, never what runs. It never reads .env.
 */
final class GetSiteVersionsTool implements RunsImmediately
{
    public function __construct(private readonly SiteVersions $versions) {}

    public function name(): string
    {
        return 'get_site_versions';
    }

    public function risk(): ToolRisk
    {
        return ToolRisk::Read;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Check which Laravel version a site runs (from composer.lock), which PHP versions the app requires (composer.json '
                .'"require.php"), and the exact PHP version on the server. Reads the server now (read-only, no approval needed) and '
                .'updates the stored versions shown by list_sites.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'site_id' => ['type' => 'integer', 'description' => 'Which site, from list_sites.'],
                ],
                'required' => ['site_id'],
            ],
        ];
    }

    public function validate(array $input, User $user): ?string
    {
        $validator = Validator::make($input, ['site_id' => ['required', 'integer']]);

        if ($validator->fails()) {
            return 'Invalid input: '.$validator->errors()->first();
        }

        return $this->site($input, $user) === null ? "No site with id {$input['site_id']} on your servers. Use list_sites to see them." : null;
    }

    public function summary(array $input, User $user): string
    {
        $site = is_numeric($input['site_id'] ?? null) ? $this->site($input, $user) : null;

        return $site ? "Check the Laravel and PHP versions of {$site->domain}" : 'Check a site\'s versions';
    }

    public function run(array $input, User $user): ToolResult
    {
        $site = $this->site($input, $user);
        $found = $this->versions->check($site);

        // Values were checked against strict patterns in SiteVersions: no free text from the
        // server reaches Claude here.
        return new ToolResult(json_encode([
            'site' => $site->domain,
            'laravel' => $found['laravel'],
            'php_required_by_app' => $found['php_constraint'],
            'php_runtime' => $found['php'],
            'note' => $found['found_lock'] ? null : 'No composer.lock in the site folder: not deployed yet, or not a Composer project.',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function site(array $input, User $user): ?Site
    {
        return Site::query()->whereKey((int) $input['site_id'])->whereIn('server_id', $user->servers()->select('id'))->with('server')->first();
    }
}
