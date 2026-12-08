<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/*
|--------------------------------------------------------------------------
| MySQL version
|--------------------------------------------------------------------------
|
| The Docker stack runs MySQL 8.4 unless MYSQL_VERSION in .env says
| otherwise. Moving to a newer line is one-way: MySQL 8.4 can't open a data
| directory a newer MySQL has upgraded. So a compose file that quietly went
| back to 8.4 (a release from before the setting, or a fresh copy over a
| hand-edited image line) would leave the database unable to start.
*/

it('runs the mysql and backup containers on MYSQL_VERSION, 8.4 by default', function () {
    $services = Yaml::parseFile(base_path('docker/docker-compose.yml'))['services'];

    expect($services['mysql']['image'])->toBe('mysql:${MYSQL_VERSION:-8.4}')
        ->and($services['backup']['image'])->toBe('mysql:${MYSQL_VERSION:-8.4}');
});

describe('lineledger upgrade', function () {
    beforeEach(function () {
        if ((new ExecutableFinder)->find('jq') === null) {
            $this->markTestSkipped('jq is not installed.');
        }

        $this->dir = sys_get_temp_dir().'/lineledger-droplet-'.bin2hex(random_bytes(4));
        $this->bin = $this->dir.'/bin';
        File::ensureDirectoryExists($this->bin);

        $current = (string) file_get_contents(base_path('docker/docker-compose.yml'));
        $this->compose = [
            'reads the setting' => $current,
            'pins 8.4' => str_replace('mysql:${MYSQL_VERSION:-8.4}', 'mysql:8.4', $current),
            'pins 9.7' => str_replace('mysql:${MYSQL_VERSION:-8.4}', 'mysql:9.7', $current),
            'pins "9.7"' => str_replace('mysql:${MYSQL_VERSION:-8.4}', '"mysql:9.7"', $current),
            'runs another image' => str_replace('mysql:${MYSQL_VERSION:-8.4}', 'percona/percona-server:8.4', $current),
        ];

        // curl serves the target release's compose file from $NEW_COMPOSE, an
        // empty script for the other downloads, and no new lineledger command.
        File::put($this->bin.'/curl', <<<'SH'
            #!/usr/bin/env bash
            out='' url=''
            while [ $# -gt 0 ]; do
                case $1 in
                    -o) out=$2; shift ;;
                    http*) url=$1 ;;
                esac
                shift
            done
            case $url in
                */droplet/lineledger) exit 22 ;;
                */docker-compose.yml) cp "$NEW_COMPOSE" "$out" ;;
                *) printf '#!/bin/sh\n' > "$out" ;;
            esac
            SH);
        File::put($this->bin.'/docker', "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> \"\$LINELEDGER_DIR/docker.log\"\n");
        File::put($this->dir.'/backup.sh', "#!/bin/sh\n");
        chmod($this->bin.'/curl', 0755);
        chmod($this->bin.'/docker', 0755);
        chmod($this->dir.'/backup.sh', 0755);

        $this->upgrade = function (string $running, string $target, string $env) {
            File::put($this->dir.'/docker-compose.yml', $this->compose[$running]);
            File::put($this->dir.'/new-compose.yml', $this->compose[$target]);
            File::put($this->dir.'/.env', "LINELEDGER_VERSION=1.5.3\n".$env);
            File::delete($this->dir.'/docker.log');

            $process = new Process(
                [base_path('docker/digitalocean/droplet/lineledger'), 'upgrade', '1.5.4'],
                null,
                [
                    'LINELEDGER_DIR' => $this->dir,
                    'NEW_COMPOSE' => $this->dir.'/new-compose.yml',
                    'PATH' => $this->bin.':'.getenv('PATH'),
                ],
            );
            $process->run();

            return [
                'exit' => $process->getExitCode(),
                'output' => $process->getOutput().$process->getErrorOutput(),
                'env' => (string) file_get_contents($this->dir.'/.env'),
                'compose' => (string) file_get_contents($this->dir.'/docker-compose.yml'),
                'docker' => (string) @file_get_contents($this->dir.'/docker.log'),
                'leftovers' => glob($this->dir.'/*.new') ?: [],
            ];
        };
    });

    afterEach(function () {
        if (isset($this->dir)) {
            File::deleteDirectory($this->dir);
        }
    });

    it('refuses a release whose compose file would put MySQL back to 8.4', function () {
        $result = ($this->upgrade)('reads the setting', 'pins 8.4', "MYSQL_VERSION=9.7\n");

        expect($result['exit'])->not->toBe(0)
            ->and($result['output'])->toContain('ignores MYSQL_VERSION=9.7', 'staying on 1.5.3')
            ->and($result['env'])->toContain('LINELEDGER_VERSION=1.5.3')
            ->and($result['compose'])->toBe($this->compose['reads the setting'])
            ->and($result['leftovers'])->toBe([])
            ->and($result['docker'])->not->toContain('compose pull');
    });

    it('upgrades a MySQL 9.7 install to a release that reads the setting', function () {
        $result = ($this->upgrade)('reads the setting', 'reads the setting', "MYSQL_VERSION=9.7\n");

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['env'])->toContain('LINELEDGER_VERSION=1.5.4', 'MYSQL_VERSION=9.7')
            ->and($result['docker'])->toContain('compose pull', 'compose up -d');
    });

    it('carries a hand-edited MySQL image into .env before replacing the compose file', function (string $running) {
        $result = ($this->upgrade)($running, 'reads the setting', '');

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['output'])->toContain('keeping it with MYSQL_VERSION=9.7')
            ->and($result['env'])->toContain("MYSQL_VERSION=9.7\n", 'LINELEDGER_VERSION=1.5.4')
            ->and($result['compose'])->toBe($this->compose['reads the setting']);
    })->with(['pins 9.7', 'pins "9.7"']);

    it('carries only a plain mysql image', function () {
        $result = ($this->upgrade)('runs another image', 'reads the setting', '');

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['env'])->not->toContain('MYSQL_VERSION');
    });

    it('leaves an 8.4 install alone, whatever the target compose file says', function (string $running, string $target, string $env) {
        $result = ($this->upgrade)($running, $target, $env);

        expect($result['exit'])->toBe(0, $result['output'])
            ->and($result['env'])->toContain('LINELEDGER_VERSION=1.5.4')
            ->and($result['output'])->not->toContain('MYSQL_VERSION');
    })->with([
        'default install, older release' => ['reads the setting', 'pins 8.4', ''],
        'explicit 8.4, older release' => ['reads the setting', 'pins 8.4', "MYSQL_VERSION=8.4\n"],
        'an install from before the setting' => ['pins 8.4', 'reads the setting', ''],
    ]);
});
