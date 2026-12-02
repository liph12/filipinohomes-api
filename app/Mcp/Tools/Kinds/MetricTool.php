<?php

namespace App\Mcp\Tools\Kinds;

use App\Mcp\Support\Asks;
use App\Mcp\Support\McpActor;
use App\Mcp\Support\Refusal;
use App\Mcp\Tools\ReportTool;
use App\Services\FhOne\MetricService;
use App\Services\Reports\Executive\MetricRegistry;
use App\Services\Reports\Executive\ReportRange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * One number, or up to twelve, for some days and filters, optionally with the span before it: exactly what FH One's
 * API gives (MetricService), with this person's policy deciding which numbers and filters are open and what is forced
 * on.
 *
 * `metric` is the one number, answered as its tile. `metrics` is a list of ids answered through the batch path
 * (MetricService::batch(): one report context shared by all of them, each kept under the name a single ask keeps it
 * under), as a list in the order asked where each id is its tile or says why it has none. An id that does not exist, or
 * that this person's policy does not open, or a filter that does not suit it, is that id's own error and does not
 * spoil the others. The dates and filters are the same for all.
 */
abstract class MetricTool extends ReportTool
{
    /** The most numbers one call may ask for. */
    public const MAX_METRICS = 12;

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'metric' => $schema->string()->max(80)->description('The number\'s id, like "listings.live" (find it with the catalog tool). For several, use metrics.'),
            'metrics' => $schema->array()->items($schema->string()->max(80))->min(1)->max(self::MAX_METRICS)->description('Up to '.self::MAX_METRICS.' ids for the same days and filters, answered together as a list. Use it rather than asking one at a time.'),
            'compare' => $schema->boolean()->description('Also give the span just before, with the change. Only for numbers counted over the days; a "now" number answers compare_status not_applicable.'),
            ...Asks::schema($schema, $this->policy()->filters()),
        ];
    }

    protected function rules(): array
    {
        return [
            'metric' => ['nullable', 'string', 'max:80', 'required_without:metrics'],
            'metrics' => ['nullable', 'array', 'min:1', 'max:'.self::MAX_METRICS, 'required_without:metric'],
            'metrics.*' => ['string', 'max:80'],
            'compare' => ['nullable', 'boolean'],
            ...Asks::rules($this->policy()->filters()),
        ];
    }

    /** What a caller is told for a mistake in the arguments: the first one, said for this tool's two ways of naming numbers. */
    protected function invalid(ValidationException $e): string
    {
        $errors = $e->errors();

        if (isset($errors['metric']) && isset($errors['metrics'])) {
            return 'Name a number with metric, or up to '.self::MAX_METRICS.' with metrics.';
        }

        if (isset($errors['metrics'])) {
            return 'metrics must be a list of 1 to '.self::MAX_METRICS.' number ids.';
        }

        return parent::invalid($e);
    }

    protected function answer(array $input, McpActor $actor): array
    {
        $compare = (bool) ($input['compare'] ?? false);
        $range = Asks::range($input);
        $filters = Asks::filters($input, $this->policy(), $actor);

        if (! isset($input['metrics'])) {
            return app(MetricService::class)->value($this->metric((string) $input['metric']), $range, $filters, $compare);
        }

        return $this->several($this->ids($input), $range, $filters, $compare);
    }

    /** @return list<string> the numbers asked for, once each, in the order asked */
    private function ids(array $input): array
    {
        return array_values(array_unique([
            ...(isset($input['metric']) && $input['metric'] !== '' ? [(string) $input['metric']] : []),
            ...array_map('strval', (array) $input['metrics']),
        ]));
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, int|string>  $filters
     * @return array<string, mixed>
     */
    private function several(array $ids, ReportRange $range, array $filters, bool $compare): array
    {
        $errors = [];
        $open = [];

        foreach ($ids as $id) {
            if (! MetricRegistry::has($id)) {
                $errors[$id] = ['error' => 'unknown_metric', 'message' => "There is no number called '{$id}'. List them with the catalog tool."];
            } elseif (! $this->policy()->allowsMetric($id)) {
                $errors[$id] = ['error' => 'not_available', 'message' => "'{$id}' is not available to your account. The catalog tool lists the numbers you can ask for."];
            } else {
                $open[] = $id;
            }
        }

        $batch = $open === []
            ? ['results' => [], 'errors' => [], 'generated_at' => Carbon::now(ReportRange::TZ)->toIso8601String()]
            : app(MetricService::class)->batch($open, $compare ? $open : [], $range, $filters);

        $answers = [];
        foreach ($ids as $id) {
            $answers[] = $batch['results'][$id]
                ?? ['metric' => $id] + ($errors[$id] ?? $batch['errors'][$id] ?? ['error' => 'no_answer', 'message' => "'{$id}' could not be answered."]);
        }

        return [
            'asked' => count($ids),
            'answered' => count($batch['results']),
            'metrics' => $answers,
            'generated_at' => $batch['generated_at'],
        ];
    }

    /** @throws InvalidArgumentException when there is no such number, or this person may not ask for it */
    protected function metric(string $metric): string
    {
        if (! MetricRegistry::has($metric)) {
            throw new InvalidArgumentException("There is no number called '{$metric}'. List them with the catalog tool.");
        }

        if (! $this->policy()->allowsMetric($metric)) {
            throw new Refusal("'{$metric}' is not available to your account. The catalog tool lists the numbers you can ask for.");
        }

        return $metric;
    }
}
