<?php

namespace Datacrest\Automation\Foundation\Ai;

use Throwable;

/**
 * The only way module code calls AI. For every call it:
 *  1. refuses personal data / credentials in the prompt (DataPolicy),
 *  2. picks the model for the task and reserves its worst-case cost against the budget (BudgetGuard),
 *  3. calls the provider (with its own retries),
 *  4. decodes and re-validates the JSON against the request schema (AI output is untrusted),
 *  5. records tokens, cost and outcome in ai_usage_logs (prompts and answers are NOT stored there).
 */
class AiClient
{
    public function __construct(
        private readonly AiProvider $provider,
        private readonly BudgetGuard $budget,
        private readonly PriceTable $prices,
        private readonly JsonSchemaValidator $validator = new JsonSchemaValidator(),
    ) {
    }

    public function run(AiRequest $req): AiResult
    {
        DataPolicy::assertClean($req->system, $req->user);
        $model   = $this->prices->modelFor($req->task);
        $usageId = $this->budget->reserve($req, $model);
        $started = hrtime(true);

        $resp = null;
        try {
            $resp = $this->provider->complete($req, $model);
            $data = json_decode($resp->text, true);
            if (! is_array($data)) {
                throw new AiException('invalid_json', 'The AI answer was not valid JSON.', true, $resp);
            }
            $errors = $this->validator->validate($data, $req->schema);
            if ($errors !== []) {
                throw new AiException('schema_mismatch', 'The AI answer did not match the expected structure: ' . implode('; ', array_slice($errors, 0, 5)), true, $resp);
            }

            $ms   = $this->ms($started);
            $cost = $this->prices->cost($model, $resp->tokensIn, $resp->tokensOut);
            $this->budget->settle($usageId, true, $resp->tokensIn, $resp->tokensOut, $cost, $ms);

            return new AiResult($data, $resp->model, $resp->tokensIn, $resp->tokensOut, $cost, $ms, $usageId);
        } catch (Throwable $e) {
            $resp ??= $e instanceof AiException ? $e->response : null;
            $code = $e instanceof AiException ? $e->errorCode : 'exception';
            // Tokens known → bill them. Unknown outcome on a network error → keep the reservation as the cost (conservative).
            $cost = $resp ? $this->prices->cost($model, $resp->tokensIn, $resp->tokensOut)
                : ($code === 'network' ? $this->reservedCost($req, $model) : 0.0);
            $this->budget->settle($usageId, false, $resp->tokensIn ?? 0, $resp->tokensOut ?? 0, $cost, $this->ms($started), substr($code, 0, 64));

            throw $e;
        }
    }

    /**
     * Embeddings for short texts (course titles only). Same data policy, budget reservation and usage log as run().
     *
     * @param list<string> $texts
     *
     * @return array{vectors: list<list<float>>, tokens: int, cost: float, usage_id: int}
     */
    public function embed(string $task, array $texts, string $model, int $dimensions, string $module = 'AUTO_COURSE', ?int $jobId = null): array
    {
        if (! $this->provider instanceof EmbeddingProvider) {
            throw new AiConfigException('The AI provider cannot create embeddings.');
        }
        if ($texts === [] || count($texts) > 2048) {
            throw new \InvalidArgumentException('Embed between 1 and 2048 texts per call.');
        }
        $joined = implode("\n", $texts);
        DataPolicy::assertClean($joined);
        // Reservation: input tokens estimated like any request (no output tokens are billed for embeddings).
        $req     = new AiRequest($task, 'embed.v1', '', $joined, 'embedding', [], 1, null, $module, $jobId);
        $usageId = $this->budget->reserve($req, $model);
        $started = hrtime(true);
        try {
            $r = $this->provider->embed(array_values($texts), $model, $dimensions);
            if (count($r['vectors']) !== count($texts)) {
                throw new AiException('bad_response', 'Wrong number of embeddings returned.', true);
            }
            $cost = $this->prices->cost($model, $r['tokens'], 0);
            $this->budget->settle($usageId, true, $r['tokens'], 0, $cost, $this->ms($started));

            return ['vectors' => $r['vectors'], 'tokens' => $r['tokens'], 'cost' => $cost, 'usage_id' => $usageId];
        } catch (Throwable $e) {
            $code = $e instanceof AiException ? $e->errorCode : 'exception';
            $cost = $code === 'network' ? $this->reservedCost($req, $model) : 0.0;
            $this->budget->settle($usageId, false, 0, 0, $cost, $this->ms($started), substr($code, 0, 64));

            throw $e;
        }
    }

    private function reservedCost(AiRequest $req, string $model): float
    {
        return $this->prices->cost($model, $req->estimatedInputTokens(), $req->maxOutputTokens);
    }

    private function ms(int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
