<?php

declare(strict_types=1);

namespace OpenColibri\Starter\Fixtures\Tasks;

use Castor\Api\Attribute\AsApi;
use Castor\Attribute\AsArgument;
use Castor\Attribute\AsOption;
use Castor\Attribute\AsTask;
use Castor\Exception\ProblemException;
use OpenColibri\Starter\Core\App;
use OpenColibri\Starter\Core\Dataset\Dataset;
use OpenColibri\Starter\Core\Dataset\Datasets;
use OpenColibri\Starter\Fixtures\CatalogLoader;
use OpenColibri\Starter\Fixtures\CatalogTarget;

use function Castor\input;
use function Castor\io;

/**
 * Lists the datasets, and loads one: as a whole new store, or as the catalog of one channel. See
 * docs/datasets/index.md.
 */
final readonly class DatasetTasks
{
    public function __construct(
        private App $app,
    ) {}

    /**
     * @return iterable<int, array{task: AsTask, function: callable}>
     */
    public function __invoke(): iterable
    {
        yield [
            'task' => new AsTask('list', 'sylius:dataset', 'List the datasets that can be loaded into the shop'),
            /** @phpstan-ignore-next-line  */
            'function' => #[AsApi] function (): void {
                self::writeList(array_values(array_map(static fn(Dataset $dataset): array => $dataset->describe(), Datasets::all())));
            },
        ];

        yield [
            'task' => new AsTask('load', 'sylius:dataset', 'Load a dataset: a whole new store, or the catalog of one channel'),
            /** @phpstan-ignore-next-line  */
            'function' => #[AsApi(async: true, lock: 'sylius:database')] function (
                #[AsArgument(description: 'Dataset slug (see sylius:dataset:list)')]
                ?string $dataset = null,
                #[AsOption(description: 'Only replace the catalog of this channel and keep the rest of the shop: WEB_STORE (the default channel) or the code of a channel of its own, created if needed')]
                ?string $channel = null,
                #[AsOption(description: 'Hostname of a channel of its own (default: <channel>.<domain>)')]
                ?string $hostname = null,
                #[AsOption(description: 'Maximum number of products')]
                ?int $limit = null,
                #[AsOption(description: 'Replace the whole store without asking (without --channel)')]
                bool $yes = false,
            ): void {
                $this->run(function () use ($dataset, $channel, $hostname, $limit, $yes): void {
                    $dataset = Datasets::get($dataset ?? io()->choice('Which dataset would you like to load?', array_keys(Datasets::all())));
                    $purge = null === $channel || '' === trim($channel);
                    $target = $purge
                        ? CatalogTarget::defaultChannel($dataset->name())
                        : CatalogTarget::forChannel($channel, $dataset->name(), $hostname ?? $this->hostname($channel));

                    if ($purge && !$yes && !(input()->isInteractive() && io()->confirm(\sprintf('Replace the whole store with the %s dataset? Orders, customers and channel settings are deleted.', $dataset->slug), false))) {
                        throw new ProblemException('Nothing changed. Pass --yes to replace the whole store, or --channel=WEB_STORE to only replace the catalog of the default channel.');
                    }

                    $loader = new CatalogLoader($this->app);

                    io()->title(match (true) {
                        $purge => \sprintf('Loading dataset %s into a new store', $dataset->slug),
                        $target->isDefaultChannel() => \sprintf('Loading dataset %s into the default channel', $dataset->slug),
                        default => \sprintf('Loading dataset %s into channel %s (%s)', $dataset->slug, $target->channelCode, $target->hostname ?? 'no hostname'),
                    });
                    $loader->generate($dataset, $target, $limit);
                    $loader->load($target, $purge);
                    io()->success(\sprintf('Dataset %s loaded.', $dataset->slug));
                });
            },
        ];

        yield [
            'task' => new AsTask('unload', 'sylius:dataset', 'Remove the catalog loaded by sylius:dataset:load'),
            /** @phpstan-ignore-next-line  */
            'function' => #[AsApi(async: true, lock: 'sylius:database')] function (
                #[AsOption(description: 'The channel of the catalog: WEB_STORE (the default) keeps the channel, any other one is removed with it')]
                string $channel = CatalogTarget::DEFAULT_CHANNEL,
            ): void {
                $this->run(function () use ($channel): void {
                    $target = CatalogTarget::forChannel($channel, 'Catalog');
                    (new CatalogLoader($this->app))->unload($target);
                    io()->success($target->isDefaultChannel() ? 'Catalog removed from the default channel.' : \sprintf('Channel %s and its catalog removed.', $target->channelCode));
                });
            },
        ];
    }

    /**
     * JSON on non-TTY (castor-api, pipes), a table when a human is at a terminal.
     *
     * @param list<array<string, mixed>> $datasets
     */
    public static function writeList(array $datasets, ?bool $tty = null): void
    {
        if (!($tty ?? stream_isatty(\STDOUT))) {
            io()->writeln(json_encode($datasets, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));

            return;
        }

        if ([] === $datasets) {
            io()->writeln('No datasets found.');

            return;
        }

        io()->table(['Name', 'Slug', 'Source', 'Products', 'Images', 'Collections'], array_map(static fn(array $dataset): array => [
            $dataset['name'],
            $dataset['slug'],
            $dataset['builtIn'] ? 'built-in' : (string) ($dataset['source'] ?? '—'),
            (string) $dataset['productCount'],
            \sprintf('%d/%d', $dataset['imageCount'], $dataset['productCount']),
            (string) $dataset['collectionCount'],
        ], $datasets));
    }

    private function hostname(string $channel): ?string
    {
        $domain = trim((string) $this->app->domain());

        return '' !== $domain ? strtolower(str_replace('_', '-', trim($channel))) . '.' . $domain : null;
    }

    /**
     * Errors end the task with a non-zero exit code, so castor-api reports the run as failed.
     */
    private function run(callable $callback): void
    {
        try {
            $callback();
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            throw new ProblemException($exception->getMessage(), previous: $exception);
        }
    }
}
