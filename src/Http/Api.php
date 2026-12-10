<?php

declare(strict_types=1);

namespace Ledger\Http;

use Ledger\Application\LedgerService;
use Ledger\Domain\Bet;
use Ledger\Domain\Conflict;
use Ledger\Domain\InsufficientFunds;
use Ledger\Domain\LedgerException;
use Ledger\Domain\NotFound;
use Ledger\Domain\Wallet;
use Ledger\Support\Uuid;

/**
 * A deliberately small JSON API. It exists to prove the money core over HTTP;
 * auth, rate limiting and an API gateway belong to the platform around it.
 */
final class Api
{
    public function __construct(private readonly LedgerService $service, private readonly \PDO $pdo)
    {
    }

    public function handle(): void
    {
        $started = microtime(true);
        $requestId = $this->requestId();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        header('X-Request-Id: ' . $requestId);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        try {
            [$status, $body] = $this->route($method, $path);
        } catch (NotFound $e) {
            [$status, $body] = [404, ['error' => 'not_found', 'message' => $e->getMessage()]];
        } catch (InsufficientFunds $e) {
            [$status, $body] = [409, ['error' => 'insufficient_funds', 'message' => $e->getMessage()]];
        } catch (Conflict $e) {
            [$status, $body] = [409, ['error' => 'conflict', 'message' => $e->getMessage()]];
        } catch (LedgerException $e) {
            [$status, $body] = [422, ['error' => 'invalid_request', 'message' => $e->getMessage()]];
        } catch (\Throwable $e) {
            error_log(json_encode([
                'level' => 'error',
                'request_id' => $requestId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ], JSON_UNESCAPED_SLASHES) ?: 'error');
            [$status, $body] = [500, ['error' => 'internal_error', 'message' => 'Internal error.']];
        }

        $this->respond($status, $body);
        error_log(json_encode([
            'level' => 'info',
            'request_id' => $requestId,
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'duration_ms' => round((microtime(true) - $started) * 1000, 2),
        ], JSON_UNESCAPED_SLASHES) ?: 'request');
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function route(string $method, string $path): array
    {
        if ($method === 'GET' && $path === '/health') {
            return $this->health();
        }

        if ($path === '/api/wallets' && $method === 'POST') {
            return $this->createWallet();
        }

        if (preg_match('#^/api/wallets/([0-9a-f-]{36})$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed('GET');
            }

            return [200, $this->walletJson($this->service->getWallet($m[1]))];
        }

        if (preg_match('#^/api/wallets/([0-9a-f-]{36})/deposits$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                return $this->methodNotAllowed('POST');
            }

            return $this->deposit($m[1]);
        }

        if (preg_match('#^/api/wallets/([0-9a-f-]{36})/bets$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                return $this->methodNotAllowed('POST');
            }

            return $this->placeBet($m[1]);
        }

        if (preg_match('#^/api/wallets/([0-9a-f-]{36})/ledger$#', $path, $m) === 1) {
            if ($method !== 'GET') {
                return $this->methodNotAllowed('GET');
            }

            return $this->ledger($m[1]);
        }

        if (preg_match('#^/api/bets/([0-9a-f-]{36})/settle$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                return $this->methodNotAllowed('POST');
            }

            return $this->settleBet($m[1]);
        }

        if (preg_match('#^/api/bets/([0-9a-f-]{36})/cancel$#', $path, $m) === 1) {
            if ($method !== 'POST') {
                return $this->methodNotAllowed('POST');
            }

            return $this->cancelBet($m[1]);
        }

        throw new NotFound('Route not found.');
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function health(): array
    {
        $this->pdo->query('SELECT 1');

        return [200, ['status' => 'ok', 'database' => 'ok', 'time' => gmdate('c')]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function createWallet(): array
    {
        $data = $this->jsonBody();
        $playerId = $data['player_id'] ?? null;

        if (!is_string($playerId) || preg_match('/^[A-Za-z0-9._-]{3,64}$/', $playerId) !== 1) {
            throw new LedgerException('"player_id" must be 3-64 chars: letters, digits, dot, underscore, dash.');
        }

        $currency = $data['currency'] ?? 'EUR';
        if (!is_string($currency) || preg_match('/^[A-Z]{3}$/', strtoupper($currency)) !== 1) {
            throw new LedgerException('"currency" must be an ISO-4217 code.');
        }

        $wallet = $this->service->createWallet($playerId, $currency);

        return [201, $this->walletJson($wallet)];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function deposit(string $walletId): array
    {
        $key = $this->idempotencyKey();
        $data = $this->jsonBody();
        $amount = $this->intField($data, 'amount_minor', 1, 100_000_000);

        [$wallet, $replayed] = $this->service->deposit($walletId, $amount, $key);

        return [$replayed ? 200 : 201, $this->walletJson($wallet) + ['replayed' => $replayed]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function placeBet(string $walletId): array
    {
        $key = $this->idempotencyKey();
        $data = $this->jsonBody();
        $stake = $this->intField($data, 'stake_minor', 1, 100_000_000);
        $odds = $this->intField($data, 'odds_milli', 1000, 100000);

        [$bet, $replayed] = $this->service->placeBet($walletId, $stake, $odds, $key);

        return [$replayed ? 200 : 201, $this->betJson($bet) + ['replayed' => $replayed]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function settleBet(string $betId): array
    {
        $data = $this->jsonBody();
        $outcome = $data['outcome'] ?? null;

        if (!is_string($outcome) || !in_array($outcome, [Bet::WON, Bet::LOST], true)) {
            throw new LedgerException('"outcome" must be "won" or "lost".');
        }

        [$bet, $replayed] = $this->service->settleBet($betId, $outcome);

        return [200, $this->betJson($bet) + ['replayed' => $replayed]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function cancelBet(string $betId): array
    {
        [$bet, $replayed] = $this->service->cancelBet($betId);

        return [200, $this->betJson($bet) + ['replayed' => $replayed]];
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function ledger(string $walletId): array
    {
        $limit = isset($_GET['limit']) && is_string($_GET['limit']) ? (int) $_GET['limit'] : 50;
        $entries = $this->service->ledger($walletId, $limit);

        return [200, ['wallet_id' => $walletId, 'count' => count($entries), 'entries' => $entries]];
    }

    /**
     * @return array<string, mixed>
     */
    private function walletJson(Wallet $wallet): array
    {
        return [
            'id' => $wallet->id,
            'player_id' => $wallet->playerId,
            'currency' => $wallet->currency,
            'balance_minor' => $wallet->balance()->minor,
            'balance' => $wallet->balance()->format(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function betJson(Bet $bet): array
    {
        return [
            'id' => $bet->id,
            'wallet_id' => $bet->walletId,
            'stake_minor' => $bet->stake->minor,
            'odds_milli' => $bet->oddsMilli,
            'status' => $bet->status(),
            'payout_minor' => $bet->payout()->minor,
            'payout' => $bet->payout()->format(),
            'created_at' => $bet->createdAt->format('c'),
            'settled_at' => $bet->settledAt()?->format('c'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
        if (!str_starts_with(strtolower($contentType), 'application/json')) {
            throw new LedgerException('Content-Type must be application/json.');
        }

        try {
            $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new LedgerException('Malformed JSON body.');
        }

        if (!is_array($data)) {
            throw new LedgerException('JSON body must be an object.');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function intField(array $data, string $name, int $min, int $max): int
    {
        $value = $data[$name] ?? null;

        if (!is_int($value)) {
            throw new LedgerException(sprintf('"%s" must be an integer in minor units.', $name));
        }

        if ($value < $min || $value > $max) {
            throw new LedgerException(sprintf('"%s" must be between %d and %d.', $name, $min, $max));
        }

        return $value;
    }

    private function idempotencyKey(): string
    {
        $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;

        if (!is_string($key) || preg_match('/^[A-Za-z0-9._:-]{8,128}$/', $key) !== 1) {
            throw new LedgerException('Send an "Idempotency-Key" header: 8-128 chars [A-Za-z0-9._:-].');
        }

        return $key;
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function methodNotAllowed(string $allowed): array
    {
        header('Allow: ' . $allowed);

        return [405, ['error' => 'method_not_allowed', 'message' => 'Use ' . $allowed . '.']];
    }

    private function requestId(): string
    {
        $incoming = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;

        return is_string($incoming) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $incoming) === 1
            ? $incoming
            : Uuid::v4();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), PHP_EOL;
    }
}
