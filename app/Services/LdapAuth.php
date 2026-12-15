<?php

namespace App\Services;

/**
 * Sign-in against Hume Active Directory, with a local administrator as fallback.
 * Returns [user, error]: exactly one of them is null.
 */
class LdapAuth
{
    public function attempt(string $username, string $password): array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return [null, 'Username and password are required.'];
        }

        $localUser = (string) config('tpm.local_admin.user');
        if ($localUser !== '' && strcasecmp($username, $localUser) === 0) {
            $localPassword = (string) config('tpm.local_admin.password');
            if ($localPassword !== '' && hash_equals($localPassword, $password)) {
                return [[
                    'username' => $localUser,
                    'display_name' => 'System Administrator',
                    'email' => 'admin@'.config('tpm.ldap.domain'),
                    'department' => 'Plant Management',
                    'title' => 'System Administrator',
                    'role' => 'admin',
                    'source' => 'local',
                ], null];
            }

            return [null, 'Invalid local administrator credentials.'];
        }

        if (! config('tpm.ldap.enabled')) {
            return [null, 'Active Directory authentication is currently disabled in system settings.'];
        }

        return $this->directory($username, $password);
    }

    /** Bind to the directory as the person, then read their name, title and groups. */
    protected function directory(string $username, string $password): array
    {
        $domain = (string) config('tpm.ldap.domain');
        $netbios = strtoupper(explode('.', $domain)[0]);
        if (str_contains($username, '@')) {
            $account = explode('@', $username)[0];
            $candidates = [$username, "$netbios\\$account"];
        } elseif (str_contains($username, '\\')) {
            $account = explode('\\', $username)[1];
            $candidates = [$username, "$account@$domain"];
        } else {
            $account = $username;
            $candidates = ["$username@$domain", "$netbios\\$username", $username];
        }

        $host = (string) config('tpm.ldap.host');
        $port = (int) config('tpm.ldap.port');
        $link = $this->connect();
        if (! $link) {
            return [null, "Cannot connect to Active Directory server ($host:$port). Please check network."];
        }

        $bound = false;
        foreach ($candidates as $candidate) {
            if (@ldap_bind($link, $candidate, $password)) {
                $bound = true;
                break;
            }
            if (ldap_errno($link) === -1) { // server down / unreachable
                return [null, "Cannot connect to Active Directory server ($host:$port). Please check network."];
            }
        }
        if (! $bound) {
            return [null, 'Invalid Active Directory credentials. Please check your username and domain password.'];
        }

        $user = [
            'username' => $account,
            'display_name' => $account,
            'email' => "$account@$domain",
            'department' => '',
            'title' => '',
            'role' => 'supervisor',
            'source' => 'ldap',
        ];

        $filter = '(&(objectClass=user)(sAMAccountName='.ldap_escape($account, '', LDAP_ESCAPE_FILTER).'))';
        $search = @ldap_search($link, (string) config('tpm.ldap.base_dn'), $filter,
            ['displayName', 'mail', 'department', 'title', 'memberOf']);
        $entries = $search ? @ldap_get_entries($link, $search) : false;
        if ($entries && ($entries['count'] ?? 0) > 0) {
            $entry = $entries[0];
            $user['display_name'] = $entry['displayname'][0] ?? $user['display_name'];
            $user['email'] = $entry['mail'][0] ?? $user['email'];
            $user['department'] = $entry['department'][0] ?? '';
            $user['title'] = $entry['title'][0] ?? '';
            $groups = $entry['memberof'] ?? [];
            unset($groups['count']);
            $text = strtolower(implode(' ', $groups).' '.$user['title']);
            if (str_contains($text, 'admin') || str_contains($text, 'manager')) {
                $user['role'] = 'admin';
            }
        }
        @ldap_unbind($link);

        return [$user, null];
    }

    /** Can the server reach the directory? Used by the IT / System page. */
    public function status(): array
    {
        $start = microtime(true);
        $info = [
            'host' => config('tpm.ldap.host'),
            'port' => config('tpm.ldap.port'),
            'use_ssl' => config('tpm.ldap.use_ssl'),
            'base_dn' => config('tpm.ldap.base_dn'),
            'domain' => config('tpm.ldap.domain'),
        ];
        $link = $this->connect();
        $ok = $link && @ldap_bind($link);
        $info['status'] = $ok ? 'connected' : 'error';
        if (! $ok) {
            $info['error'] = $link ? ldap_error($link) : 'The LDAP extension could not open a connection.';
        }
        $info['latency_ms'] = round((microtime(true) - $start) * 1000, 2);

        return $info;
    }

    /**
     * People in the directory, for "Fill in from Active Directory" in Plant Setup.
     * Needs a look-up account (LDAP_BIND_USER / LDAP_BIND_PASSWORD). Without one the list is empty.
     */
    public function directoryUsers(): array
    {
        $account = (string) config('tpm.ldap.bind_user');
        $password = (string) config('tpm.ldap.bind_password');
        if (! config('tpm.ldap.enabled') || $account === '' || $password === '' || ! ($link = $this->connect())) {
            return [];
        }
        $users = [];
        if (@ldap_bind($link, $account, $password)) {
            $search = @ldap_search($link, (string) config('tpm.ldap.base_dn'), '(&(objectCategory=person)(objectClass=user)(sAMAccountName=*))',
                ['sAMAccountName', 'displayName', 'mail', 'department', 'employeeNumber'], 0, 1000);
            $entries = $search ? @ldap_get_entries($link, $search) : false;
            for ($i = 0; $entries && $i < ($entries['count'] ?? 0); $i++) {
                $name = trim((string) ($entries[$i]['samaccountname'][0] ?? ''));
                if ($name === '' || str_ends_with($name, '$')) {
                    continue;
                }
                $users[] = [
                    'username' => $name,
                    'name' => (string) ($entries[$i]['displayname'][0] ?? $name),
                    'mail' => (string) ($entries[$i]['mail'][0] ?? ''),
                    'number' => (string) ($entries[$i]['employeenumber'][0] ?? ''),
                    'department' => (string) ($entries[$i]['department'][0] ?? ''),
                ];
            }
            usort($users, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
        }
        @ldap_unbind($link);

        return $users;
    }

    protected function connect()
    {
        if (! function_exists('ldap_connect')) {
            return null;
        }
        $scheme = config('tpm.ldap.use_ssl') ? 'ldaps' : 'ldap';
        $link = @ldap_connect($scheme.'://'.config('tpm.ldap.host').':'.config('tpm.ldap.port'));
        if (! $link) {
            return null;
        }
        ldap_set_option($link, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($link, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($link, LDAP_OPT_NETWORK_TIMEOUT, 4);

        return $link;
    }
}
