<?php

namespace App\Services\Documents\Extraction\PdfEngine;

use Symfony\Component\Process\Process;

/**
 * Resolves Node.js + lms_k12/pdf-engine availability and builds a safe child environment.
 * Mirrors App\Services\VideoGeneration\EngineReadiness for Windows and Linux compatibility.
 */
class PdfEngineReadiness
{
    public const MIN_NODE_VERSION = '20.16.0';

    public function engineDir(): string
    {
        return rtrim((string) config('pdf_engine.dir'), '/\\');
    }

    public function cliScript(): string
    {
        return $this->engineDir() . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'pdf-engine.mjs';
    }

    /**
     * Resolve Node.js executable from configuration, PATH, or standard OS locations.
     * Returns null when no executable file can be located (or configured explicit path does not exist).
     */
    public function resolveNode(): ?string
    {
        $configured = trim((string) config('pdf_engine.node', 'node'));
        $isWin = DIRECTORY_SEPARATOR === '\\';

        if ($configured !== '' && $configured !== 'node') {
            return (is_file($configured) && ($isWin || is_executable($configured))) ? $configured : null;
        }

        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . ($isWin ? 'node.exe' : 'node');
            if (is_file($candidate) && ($isWin || is_executable($candidate))) {
                return $candidate;
            }
        }

        $candidates = $isWin
            ? [
                (string) getenv('ProgramFiles') . '\\nodejs\\node.exe',
                (string) getenv('ProgramFiles(x86)') . '\\nodejs\\node.exe',
                (string) getenv('LOCALAPPDATA') . '\\Programs\\nodejs\\node.exe',
                (string) getenv('APPDATA') . '\\npm\\node.exe',
            ]
            : ['/usr/local/bin/node', '/usr/bin/node', '/opt/homebrew/bin/node', '/snap/bin/node'];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && ($isWin || is_executable($candidate))) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Validate engine availability and confirm the CLI `describe` contract.
     *
     * @return array{ok:bool,problems:list<string>,node:?string,nodeVersion:?string,dir:string,describe:?array<string,mixed>}
     */
    public function check(): array
    {
        $dir = $this->engineDir();
        $problems = [];
        $node = $this->resolveNode();
        $nodeVersion = null;
        $describe = null;

        if ($node === null) {
            $problems[] = 'Node.js executable was not found (configure PDF_ENGINE_NODE).';
        }
        if ($dir === '' || !is_dir($dir)) {
            $problems[] = 'PDF engine directory does not exist (configure PDF_ENGINE_DIR).';
        } elseif (!is_file($this->cliScript())) {
            $problems[] = 'PDF engine CLI script (bin/pdf-engine.mjs) was not found.';
        } elseif (!is_dir($dir . DIRECTORY_SEPARATOR . 'node_modules')) {
            $problems[] = 'PDF engine dependencies (node_modules) are missing; run npm ci inside PDF_ENGINE_DIR.';
        }

        if ($problems === [] && $node !== null) {
            try {
                $vp = new Process([$node, '--version'], $dir, $this->env($node));
                $vp->setTimeout(15);
                $vp->run();
                if ($vp->isSuccessful()) {
                    $nodeVersion = ltrim(trim($vp->getOutput()), 'v');
                    if (version_compare($nodeVersion, self::MIN_NODE_VERSION, '<')) {
                        $problems[] = "Node.js >= " . self::MIN_NODE_VERSION . " is required (found {$nodeVersion}).";
                    }
                } else {
                    $problems[] = 'Node.js failed to report its version.';
                }
            } catch (\Throwable) {
                $problems[] = 'Failed to execute Node.js.';
            }
        }

        if ($problems === [] && $node !== null) {
            try {
                $dp = new Process([$node, $this->cliScript(), 'describe'], $dir, $this->env($node));
                $dp->setTimeout(15);
                $dp->run();
                $decoded = json_decode(trim($dp->getOutput()), true);
                if (!$dp->isSuccessful() || !is_array($decoded) || ($decoded['schema']['version'] ?? null) === null) {
                    $problems[] = 'PDF engine describe command did not return a valid contract.';
                } else {
                    $describe = $decoded;
                }
            } catch (\Throwable) {
                $problems[] = 'Failed to run PDF engine describe check.';
            }
        }

        return [
            'ok' => $problems === [],
            'problems' => $problems,
            'node' => $node,
            'nodeVersion' => $nodeVersion,
            'dir' => $dir,
            'describe' => $describe,
        ];
    }

    /**
     * Assert the engine is ready or throw a typed PdfEngineException.
     *
     * @return array{ok:bool,problems:list<string>,node:string,nodeVersion:?string,dir:string,describe:array<string,mixed>}
     */
    public function assertReady(): array
    {
        $status = $this->check();
        if (!$status['ok']) {
            $msg = implode(' ', $status['problems']);
            // Missing Node binary / engine directory / missing deps require host intervention, not blind queue retries.
            throw new PdfEngineException('engine_unavailable', $msg, 1, false, 'environment');
        }

        return $status;
    }

    /**
     * Build a minimal, cross-platform environment for the Node child process.
     * Never forwards secrets or ambient PDF_ENGINE_PASSWORD unless explicitly supplied per job.
     *
     * @return array<string,string>
     */
    public function env(?string $nodePath = null, ?string $tempDir = null): array
    {
        $env = [];
        foreach (['SystemRoot', 'windir', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'ProgramData', 'ComSpec', 'HOME', 'LANG', 'LC_ALL'] as $name) {
            $value = getenv($name);
            if ($value !== false && $value !== '') {
                $env[$name] = $value;
            }
        }
        if (DIRECTORY_SEPARATOR === '\\' && !isset($env['SystemRoot'])) {
            $env['SystemRoot'] = 'C:\\Windows';
        }

        if ($tempDir !== null && $tempDir !== '') {
            $env['TEMP'] = $tempDir;
            $env['TMP'] = $tempDir;
            $env['TMPDIR'] = $tempDir;
        } else {
            foreach (['TEMP', 'TMP', 'TMPDIR'] as $name) {
                $value = getenv($name);
                if ($value !== false && $value !== '') {
                    $env[$name] = $value;
                }
            }
        }

        $basePath = (string) getenv('PATH');
        if ($nodePath !== null && is_file($nodePath)) {
            $env['PATH'] = dirname($nodePath) . ($basePath !== '' ? PATH_SEPARATOR . $basePath : '');
        } elseif ($basePath !== '') {
            $env['PATH'] = $basePath;
        }

        return $env;
    }
}
