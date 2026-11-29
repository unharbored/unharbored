<?php

declare(strict_types=1);

namespace App\Lib\Servers;

use Illuminate\Support\Facades\DB;

/**
 * The server stack on FreeBSD, for static sites only: nginx, certbot, git, a pf firewall and the deploy user. No PHP, no
 * Laravel, no databases or containers; anything else is refused with SUPPORTED, so nobody waits for a recipe that cannot work.
 *
 * Paths the rest of the platform names (/etc/nginx, /etc/letsencrypt, runuser) are made to exist rather than rewritten at
 * every use: /etc/nginx and /etc/letsencrypt are links to FreeBSD's /usr/local/etc ones, and a small runuser stands in for
 * Linux's, so the site, certificate and deploy recipes run unchanged.
 */
final class FreebsdStack
{
    public const SUPPORTED = 'FreeBSD servers run static sites only: nginx, a Let\'s Encrypt certificate and a deploy from git. PHP, Laravel, databases, containers and other services are not available on them.';

    /** pf's guard: if nothing confirms the new rules within this many seconds, the old ones are put back. */
    public const PF_GUARD_SECONDS = 90;

    public static function is(?string $nodeId): bool
    {
        return $nodeId !== null && DB::table('nodes')->where('node_id', $nodeId)->value('os') === 'freebsd';
    }

    /** The plain refusal for a FreeBSD server, or null when the server is not one. */
    public static function refusal(?string $nodeId, string $what): ?string
    {
        return self::is($nodeId) ? "{$what} is not available on this server. ".self::SUPPORTED : null;
    }

    /**
     * Default deny in, anything out. SSH, HTTP and HTTPS in over IPv4 and IPv6. ICMPv6 and DHCP are let through because the
     * machine's own addressing depends on them. Connections open when pf is switched on have no state yet, so SSH and the
     * agent's own link (from port 443 or 9443) are let in mid-stream; without that, enabling pf stalls the very session applying it.
     */
    public static function pfRules(): string
    {
        return <<<'PF'
# Managed by cloud-manager. Default deny in; 22, 80 and 443 open.
set skip on lo0
set block-policy drop
scrub in all
block in all
pass out all keep state
pass in quick inet proto icmp icmp-type echoreq
pass in quick inet6 proto icmp6 all
pass in quick inet proto udp from any port 67 to any port 68
pass in quick inet6 proto udp from any port 547 to any port 546
pass in quick proto tcp from any to any port 22 flags any keep state
pass in quick proto tcp from any to any port { 80 443 } flags S/SA keep state
pass in quick proto tcp from any port { 443 9443 } to any flags any keep state

PF;
    }

    /** @return array{name: string, steps: list<array<string, mixed>>} */
    public function spec(): array
    {
        $user = ServerStack::DEPLOY_USER;
        $sh = fn (string $id, string $script, string $why, ?string $unless = null) => ['id' => $id, 'type' => 'command', 'name' => 'sh', 'args' => ['-c', $script], 'description' => $why]
            + ($unless === null ? [] : ['unless' => ['sh', '-c', $unless]]);

        // py312-certbot is the certbot package; curl is what a deploy fetches its release with.
        $steps = [];
        foreach (['nginx', 'py312-certbot', 'git-lite', 'curl'] as $package) {
            $steps[] = ['id' => "pkg-{$package}", 'type' => 'package', 'name' => $package];
        }

        // The platform's recipes say /etc/nginx and /etc/letsencrypt; here those are links to where the packages keep them.
        $steps[] = ['id' => 'nginx-dirs', 'type' => 'command', 'name' => 'mkdir', 'args' => ['-p', '/usr/local/etc/nginx/conf.d', '/usr/local/etc/nginx/sites-enabled', '/usr/local/etc/letsencrypt'], 'description' => 'nginx and letsencrypt folders exist'];
        foreach (['nginx', 'letsencrypt'] as $dir) {
            $steps[] = $sh("link-{$dir}", "ln -s /usr/local/etc/{$dir} /etc/{$dir}", "/etc/{$dir} points at /usr/local/etc/{$dir}", "test -L /etc/{$dir}");
        }

        $steps[] = ['id' => 'deploy-user', 'type' => 'command', 'name' => 'pw', 'args' => ['useradd', $user, '-m', '-s', '/bin/sh'], 'unless' => ['id', '-u', $user], 'description' => "user {$user} exists"];
        $steps[] = ['id' => 'deploy-home', 'type' => 'dir', 'path' => "/home/{$user}", 'mode' => '0755'];
        $steps[] = ['id' => 'acme-webroot', 'type' => 'dir', 'path' => ServerStack::ACME_WEBROOT, 'mode' => '0755'];

        // Linux's runuser, for the one form the platform uses: runuser -u USER -- COMMAND ARGS...
        $steps[] = ['id' => 'runuser', 'type' => 'file', 'path' => '/usr/local/bin/runuser', 'mode' => '0755', 'content_b64' => base64_encode(<<<'SH'
#!/bin/sh
# Managed by cloud-manager: runuser -u USER -- COMMAND ARGS...
[ "$1" = "-u" ] && [ "$3" = "--" ] || { echo "usage: runuser -u USER -- COMMAND ARGS..." >&2; exit 2; }
user=$2; shift 3
cmd=""
for a in "$@"; do cmd="$cmd '$(printf %s "$a" | sed "s/'/'\\\\''/g")'"; done
exec su -m "$user" -c "exec $cmd"

SH)];

        $steps[] = ['id' => 'nginx-conf', 'type' => 'file', 'path' => '/usr/local/etc/nginx/nginx.conf', 'mode' => '0644', 'content_b64' => base64_encode($this->nginxConf())];
        $steps[] = ['id' => 'nginx-names', 'type' => 'file', 'path' => '/usr/local/etc/nginx/conf.d/00-server-names.conf', 'content_b64' => base64_encode(ServerStack::NGINX_NAMES), 'mode' => '0644'];
        $steps[] = ['id' => 'nginx-catch-all', 'type' => 'file', 'path' => '/usr/local/etc/nginx/conf.d/00-catch-all.conf', 'content_b64' => base64_encode(ServerStack::catchAll()), 'mode' => '0644'];
        $steps[] = $sh('nginx-test', 'nginx -t 2>&1', 'nginx configuration is valid');

        // Certificates renew from cron's daily periodic run; certbot only acts within 30 days of expiry.
        $steps[] = ['id' => 'certbot-renew', 'type' => 'file', 'path' => '/usr/local/etc/periodic/daily/500.certbot-renew', 'mode' => '0755', 'content_b64' => base64_encode(
            "#!/bin/sh\n# Managed by cloud-manager.\nexec /usr/local/bin/certbot renew --quiet --no-random-sleep-on-renew --deploy-hook 'service nginx reload'\n")];

        foreach (['nginx', 'cron'] as $unit) {
            $steps[] = ['id' => "svc-{$unit}", 'type' => 'service', 'name' => $unit, 'state' => 'running'];
        }
        $steps[] = ['id' => 'reload-nginx', 'type' => 'service', 'name' => 'nginx', 'state' => 'reloaded'];

        return ['name' => 'server-stack-freebsd', 'steps' => [...$steps, ...$this->firewallSteps()]];
    }

    /**
     * The firewall goes last. The new rules are checked, loaded, and a timer set that puts the old state back; the next step only
     * runs if the agent is still reachable through the new rules, and cancels the timer and makes them permanent. If this
     * connection is lost the timer undoes the change and the boot-time rules were never touched, so a bad ruleset cannot
     * lock the server out.
     *
     * @return list<array<string, mixed>>
     */
    public function firewallSteps(): array
    {
        $seconds = self::PF_GUARD_SECONDS;
        $guard = '/var/run/cm-pf-guard.pid';
        $sh = fn (string $id, string $script, string $why) => ['id' => $id, 'type' => 'command', 'name' => 'sh', 'args' => ['-c', $script], 'description' => $why];

        return [
            ['id' => 'pf-rules', 'type' => 'file', 'path' => '/etc/pf.conf.cm-new', 'mode' => '0600', 'content_b64' => base64_encode(self::pfRules())],
            $sh('pf-check', 'pfctl -n -f /etc/pf.conf.cm-new', 'firewall rules are valid'),
            $sh('pf-apply', 'set -e; '
                .'kldload -n pf; '
                // What to put back: the rules in use before, or no firewall at all.
                .'if pfctl -si 2>/dev/null | grep -q "Status: Enabled" && [ -f /etc/pf.conf ]; then back="pfctl -f /etc/pf.conf"; else back="pfctl -d"; fi; '
                ."[ ! -f {$guard} ] || kill \$(cat {$guard}) 2>/dev/null || true; "
                ."daemon -p {$guard} sh -c \"sleep {$seconds}; \$back\" </dev/null >/dev/null 2>&1; "
                .'pfctl -f /etc/pf.conf.cm-new; pfctl -e 2>/dev/null || true',
                "firewall rules loaded, with an undo in {$seconds} seconds"),
            $sh('pf-confirm', "set -e; pfctl -sr | grep -q 'port = ssh'; "
                ."[ ! -f {$guard} ] || kill \$(cat {$guard}); rm -f {$guard}; "
                .'cp /etc/pf.conf.cm-new /etc/pf.conf; sysrc pf_enable=YES pf_rules=/etc/pf.conf >/dev/null',
                'firewall rules confirmed and kept across reboots'),
        ];
    }

    private function nginxConf(): string
    {
        return <<<'CONF'
# Managed by cloud-manager.
user www;
worker_processes auto;
events { worker_connections 1024; }
http {
    include mime.types;
    default_type application/octet-stream;
    sendfile on;
    server_tokens off;
    include /usr/local/etc/nginx/conf.d/*.conf;
    include /usr/local/etc/nginx/sites-enabled/*.conf;
}

CONF;
    }
}
