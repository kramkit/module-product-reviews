<?php
declare(strict_types=1);

namespace KramKit\ProductReviews\Model\Support;

use KramKit\ProductReviews\Model\Settings;
use Magento\Framework\Exception\LocalizedException;

/** Stable store-local codes keep routing separate from authorization and translated display labels. */
class Teams
{
    public function __construct(private readonly Settings $settings)
    {
    }

    public function get(int $store): array
    {
        try {
            return $this->parse((string)$this->settings->value('support_teams', $store));
        } catch (LocalizedException) {
            // A malformed deployment override must not prevent a shopper from submitting a question.
            return [];
        }
    }

    /** @return array<string, array{label:string,roles:list<int>,prefixes:list<string>}> */
    public function parse(string $rules): array
    {
        if (strlen($rules) > 16384 || !mb_check_encoding($rules, 'UTF-8')) {
            throw new LocalizedException(__('Enter a valid support team list up to 16 KB.'));
        }
        $teams = [];
        $used = [];
        foreach (preg_split('/\R/u', $rules) as $line => $row) {
            if (trim($row) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $row));
            $code = $parts[0];
            if (count($parts) !== 4 || count($teams) >= 32 || isset($teams[$code])
                || !preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $code) || in_array($code, ['all', 'mine', 'none'], true)
                || $parts[1] === '' || mb_strlen($parts[1]) > 80 || preg_match('/[\p{Cc}\p{Cf}<>]/u', $row)
            ) {
                throw new LocalizedException(__('Check the support team code, label and four fields on line %1.', $line + 1));
            }
            $roles = [];
            if ($parts[2] !== '*') {
                foreach (array_map('trim', explode(',', $parts[2])) as $role) {
                    if (!preg_match('/\A[1-9][0-9]{0,9}\z/', $role) || (int)$role > 4294967295) {
                        throw new LocalizedException(__('Enter valid Admin role IDs on team line %1.', $line + 1));
                    }
                    $roles[(int)$role] = (int)$role;
                }
            }
            $prefixes = $parts[3] === '' ? [] : array_map('trim', explode(',', $parts[3]));
            foreach ($prefixes as $prefix) {
                if ($prefix === '' || mb_strlen($prefix) > 64 || isset($used[$prefix])
                    || ($prefix !== '*' && str_contains($prefix, '*'))
                ) {
                    throw new LocalizedException(__('Check the unique SKU prefixes on team line %1.', $line + 1));
                }
                $used[$prefix] = true;
            }
            $teams[$code] = ['label' => $parts[1], 'roles' => array_values($roles), 'prefixes' => $prefixes];
        }
        return $teams;
    }

    public function match(array $teams, string $sku): ?string
    {
        $best = null;
        $length = -1;
        foreach ($teams as $code => $team) {
            foreach ($team['prefixes'] as $prefix) {
                $prefix = $prefix === '*' ? '' : $prefix;
                if (strlen($prefix) > $length && str_starts_with($sku, $prefix)) {
                    $best = $code;
                    $length = strlen($prefix);
                }
            }
        }
        return $best;
    }

    public function memberships(array $teams, int $role): array
    {
        return $role < 1 ? [] : array_keys(array_filter($teams, static fn (array $team): bool =>
            !$team['roles'] || in_array($role, $team['roles'], true)));
    }
}
