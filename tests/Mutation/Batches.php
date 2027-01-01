<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Mutation;

use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The mutation batches of tests/Mutation/batches.json.
 *
 * A domain lists source folders, which end with "/", and source files. Each
 * PHP file of a domain must be in exactly one batch, so that the batches
 * together mutate the full domain.
 */
final readonly class Batches
{
    public const string MANIFEST = 'tests/Mutation/batches.json';

    /**
     * @param array<string, list<string>> $domains
     * @param list<Batch> $batches
     */
    private function __construct(
        public array $domains,
        public array $batches,
    ) {
    }

    public static function load(string $root): self
    {
        $json = file_get_contents($root . '/' . self::MANIFEST);
        if ($json === false) {
            throw new InvalidArgumentException('Cannot read ' . self::MANIFEST . '.');
        }

        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return self::fromArray(is_array($data) ? $data : []);
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $domains = [];
        foreach (self::map($data['domains'] ?? null, 'domains') as $name => $paths) {
            $domains[(string) $name] = self::strings($paths, "domain $name");
        }

        $batches = [];
        foreach (self::map($data['batches'] ?? null, 'batches') as $batch) {
            $batches[] = self::batch(self::map($batch, 'a batch'));
        }

        return new self($domains, $batches);
    }

    /**
     * The batches with the given names, or all the batches without a name.
     * A repeated name gives its batch once, at its first occurrence.
     *
     * @param list<string> $names
     *
     * @return list<Batch>
     */
    public function select(array $names): array
    {
        if ($names === []) {
            return $this->batches;
        }

        return array_map(function (string $name): Batch {
            foreach ($this->batches as $batch) {
                if ($batch->name === $name) {
                    return $batch;
                }
            }

            throw new InvalidArgumentException("No mutation batch has the name $name.");
        }, array_values(array_unique($names)));
    }

    /**
     * @return list<string> One sentence for each problem, or no sentence.
     */
    public function problems(string $root): array
    {
        $problems = [];
        foreach ($this->batches as $batch) {
            $domainFiles = $this->domainFiles($root, $batch->domain);
            $batchProblems = $domainFiles === null ? ["the domain $batch->domain is unknown."] : [];
            array_push($batchProblems, ...self::settingProblems($batch), ...self::outsideFiles($batch, $domainFiles));
            foreach ($batchProblems as $problem) {
                $problems[] = "Batch $batch->name: $problem";
            }
        }

        array_push($problems, ...$this->sameNames(), ...$this->ownerProblems($root));

        return $problems === [] ? Suites::problems($root, $this->batches) : $problems;
    }

    /**
     * @return list<string>
     */
    private static function settingProblems(Batch $batch): array
    {
        $problems = [];
        if ($batch->mode !== 0 && $batch->mode !== 1) {
            $problems[] = 'the route cache mode must be 0 or 1.';
        }

        if ($batch->min < 0 || $batch->min > 100) {
            $problems[] = 'the minimum score must be from 0 to 100.';
        }

        if ($batch->files === []) {
            $problems[] = 'it has no file.';
        }

        return $problems;
    }

    /**
     * @param list<string>|null $domainFiles Null for an unknown domain.
     *
     * @return list<string>
     */
    private static function outsideFiles(Batch $batch, ?array $domainFiles): array
    {
        $outside = $domainFiles === null ? [] : array_values(array_diff($batch->files, $domainFiles));

        return array_map(static fn (string $file): string => "$file is not a PHP file of domain $batch->domain.", $outside);
    }

    /**
     * @return list<string>
     */
    private function sameNames(): array
    {
        $problems = [];
        $names = array_count_values(array_map(static fn (Batch $batch): string => $batch->name, $this->batches));
        foreach ($names as $name => $count) {
            if ($count > 1) {
                $problems[] = "Two batches have the name $name.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function ownerProblems(string $root): array
    {
        $owners = array_count_values(array_merge(...array_map(static fn (Batch $batch): array => $batch->files, $this->batches)));
        $files = [];
        foreach (array_keys($this->domains) as $domain) {
            array_push($files, ...($this->domainFiles($root, $domain) ?? []));
        }

        sort($files);
        $problems = [];
        foreach (array_unique($files) as $file) {
            $count = $owners[$file] ?? 0;
            if ($count !== 1) {
                $problems[] = $count === 0 ? "$file is in no mutation batch." : "$file is in $count mutation batches.";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>|null The PHP files of the domain, or null for an unknown domain.
     */
    private function domainFiles(string $root, string $domain): ?array
    {
        if (! isset($this->domains[$domain])) {
            return null;
        }

        $files = [];
        foreach ($this->domains[$domain] as $path) {
            if (str_ends_with($path, '/')) {
                array_push($files, ...self::phpFiles($root, $path));
            } elseif (is_file("$root/$path")) {
                $files[] = $path;
            }
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $root, string $folder): array
    {
        if (! is_dir("$root/$folder")) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $folder . substr($file->getPathname(), strlen("$root/$folder"));
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @param array<mixed> $data
     */
    private static function batch(array $data): Batch
    {
        $name = $data['name'] ?? null;
        $domain = $data['domain'] ?? null;
        $mode = $data['mode'] ?? null;
        $min = $data['min'] ?? null;
        if (! is_string($name) || ! is_string($domain) || ! is_int($mode) || ! (is_float($min) || is_int($min))) {
            throw new InvalidArgumentException('A mutation batch needs a name, a domain, a mode and a min.');
        }

        return new Batch($name, $domain, $mode, (float) $min, self::strings($data['files'] ?? null, "batch $name"));
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value, string $what): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("The mutation manifest has no valid $what.");
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value, string $what): array
    {
        $strings = array_values(array_filter(self::map($value, $what), is_string(...)));
        if (count($strings) !== count(self::map($value, $what))) {
            throw new InvalidArgumentException("The mutation manifest has a path that is not a string in $what.");
        }

        return $strings;
    }
}
