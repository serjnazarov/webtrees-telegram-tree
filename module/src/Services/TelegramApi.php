<?php

declare(strict_types=1);

namespace Nazarov\Webtrees\Module\TelegramTree\Services;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * Thin wrapper around the Telegram Bot API.
 *
 * Every method returns the decoded JSON body. Errors are reported as
 * RuntimeException with the token redacted: Guzzle puts the full request URI
 * (including /bot<token>/) into its exception message, and that message ends up
 * in logs and flash messages.
 */
final class TelegramApi
{
    private Client $client;

    public function __construct(private string $token, string $proxy = '')
    {
        $config = [
            'base_uri'    => 'https://api.telegram.org/bot' . $token . '/',
            'timeout'     => 30,
            'http_errors' => false,
        ];

        if ($proxy !== '') {
            $config['proxy'] = $proxy;
        }

        $this->client = new Client($config);
    }

    /**
     * @param array<string,mixed> $params
     *
     * @return array<string,mixed>
     */
    public function call(string $method, array $params = [], int $timeout = 30): array
    {
        if ($this->token === '') {
            throw new RuntimeException('Bot token is not configured.');
        }

        try {
            $response = $this->client->post($method, [
                'form_params' => $params,
                // Для getUpdates таймаут клиента обязан быть больше серверного
                // long-poll таймаута, иначе соединение рвётся ровно на ответе.
                'timeout'     => $timeout,
            ]);
        } catch (GuzzleException $ex) {
            throw new RuntimeException($this->redact($ex->getMessage() . ' [' . $method . ']'));
        }

        $body = (string) $response->getBody();
        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new RuntimeException('Telegram returned a non-JSON answer for ' . $method . '.');
        }

        return $data;
    }

    /**
     * @param array<string,mixed>|null $replyMarkup
     *
     * @return array<string,mixed>
     */
    public function sendMessage(int|string $chatId, string $text, ?array $replyMarkup = null, string $parseMode = ''): array
    {
        $params = [
            'chat_id' => $chatId,
            'text'    => $text,
        ];

        if ($replyMarkup !== null) {
            $params['reply_markup'] = (string) json_encode($replyMarkup, JSON_UNESCAPED_UNICODE);
        }

        if ($parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }

        return $this->call('sendMessage', $params);
    }

    /**
     * Edit an existing bot message (used to move through the dialog in place).
     *
     * @param array<string,mixed>|null $replyMarkup
     *
     * @return array<string,mixed>
     */
    public function editMessageText(int|string $chatId, int $messageId, string $text, ?array $replyMarkup = null, string $parseMode = ''): array
    {
        $params = [
            'chat_id'    => $chatId,
            'message_id' => $messageId,
            'text'       => $text,
        ];

        if ($replyMarkup !== null) {
            $params['reply_markup'] = (string) json_encode($replyMarkup, JSON_UNESCAPED_UNICODE);
        }

        if ($parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }

        return $this->call('editMessageText', $params);
    }

    /**
     * Show "typing…" or "sending a file…" in the chat while work is in progress.
     *
     * @return array<string,mixed>
     */
    public function sendChatAction(int|string $chatId, string $action = 'typing'): array
    {
        return $this->call('sendChatAction', [
            'chat_id' => $chatId,
            'action'  => $action,
        ]);
    }

    /**
     * Delete a bot message (used to remove intermediate panels/statuses).
     *
     * @return array<string,mixed>
     */
    public function deleteMessage(int|string $chatId, int $messageId): array
    {
        return $this->call('deleteMessage', [
            'chat_id'    => $chatId,
            'message_id' => $messageId,
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function answerCallbackQuery(string $callbackId, string $text = ''): array
    {
        $params = ['callback_query_id' => $callbackId];

        if ($text !== '') {
            $params['text'] = $text;
        }

        return $this->call('answerCallbackQuery', $params);
    }

    /**
     * Always send pictures as documents: Telegram re-encodes sendPhoto and
     * small text inside a wide chart becomes unreadable.
     *
     * @return array<string,mixed>
     */
    public function sendDocument(int|string $chatId, string $path, string $fileName, string $caption = '', ?array $replyMarkup = null): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('File to send does not exist: ' . $fileName);
        }

        $multipart = [
            ['name' => 'chat_id', 'contents' => (string) $chatId],
            ['name' => 'document', 'contents' => fopen($path, 'rb'), 'filename' => $fileName],
        ];

        if ($caption !== '') {
            $multipart[] = ['name' => 'caption', 'contents' => $caption];
        }

        if ($replyMarkup !== null) {
            $multipart[] = ['name' => 'reply_markup', 'contents' => (string) json_encode($replyMarkup, JSON_UNESCAPED_UNICODE)];
        }

        try {
            $response = $this->client->post('sendDocument', ['multipart' => $multipart]);
        } catch (GuzzleException $ex) {
            throw new RuntimeException($this->redact($ex->getMessage() . ' [sendDocument]'));
        }

        $data = json_decode((string) $response->getBody(), true);

        if (!is_array($data)) {
            throw new RuntimeException('Telegram returned a non-JSON answer for sendDocument.');
        }

        return $data;
    }

    /**
     * @return array<string,mixed>
     */
    public function setWebhook(string $url, string $secret): array
    {
        return $this->call('setWebhook', [
            'url'             => $url,
            'secret_token'    => $secret,
            'max_connections' => 10,
            // We only need the message and callback halves of the update.
            // Leaving the default set would deliver channel posts, edits, etc.
            'allowed_updates' => (string) json_encode(['message', 'callback_query']),
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function deleteWebhook(): array
    {
        return $this->call('deleteWebhook');
    }

    /**
     * @return array<string,mixed>
     */
    public function getWebhookInfo(): array
    {
        return $this->call('getWebhookInfo');
    }

    /**
     * Длинный поллинг: Telegram держит соединение до $longPoll секунд,
     * клиентский таймаут ставим на 20 секунд больше.
     *
     * @return array<string,mixed>
     */
    public function getUpdates(int $offset, int $longPoll = 30): array
    {
        return $this->call('getUpdates', [
            'offset'          => $offset,
            'timeout'         => $longPoll,
            'allowed_updates' => (string) json_encode(['message', 'callback_query']),
        ], $longPoll + 20);
    }

    /**
     * @return array<string,mixed>
     */
    public function getMe(): array
    {
        return $this->call('getMe');
    }

    /**
     * Зарегистрировать список команд у Telegram (кнопка «Меню» и подсказка по /).
     *
     * @param list<array{command:string,description:string}> $commands
     *
     * @return array<string,mixed>
     */
    public function setMyCommands(array $commands, string $languageCode = ''): array
    {
        $params = [
            'commands' => (string) json_encode($commands, JSON_UNESCAPED_UNICODE),
        ];

        if ($languageCode !== '') {
            $params['language_code'] = $languageCode;
        }

        return $this->call('setMyCommands', $params);
    }

    private function redact(string $message): string
    {
        if ($this->token !== '') {
            $message = str_replace($this->token, 'bot<redacted>', $message);
        }

        return preg_replace('/bot\d+:[A-Za-z0-9_-]+/', 'bot<redacted>', $message) ?? $message;
    }
}
