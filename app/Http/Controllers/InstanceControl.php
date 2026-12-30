<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Storage\InstanceCredentials;
use App\Storage\OperationalSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;
use Trademinator\TelegramProtocol\ControlFailure;
use Trademinator\TelegramProtocol\ControlKind;
use Trademinator\TelegramProtocol\ControlMessage;
use Trademinator\TelegramProtocol\ControlOperation;

final class InstanceControl
{
    public function __invoke(#[\SensitiveParameter] Request $request, OperationalSettings $settings, InstanceCredentials $credentials): Response
    {
        $headers = ['Cache-Control' => 'no-store', 'Content-Type' => 'application/json'];
        if (! $request->isSecure() || $request->server->get('QUERY_STRING') || ! $request->isJson()) {
            return response('', 400, $headers);
        }
        try {
            $limit = $settings->all()['control_max_bytes'];
        } catch (Throwable) {
            return response('', 503, $headers);
        }
        $body = $request->getContent();
        if (strlen($body) > $limit) {
            return response('', 413, $headers);
        }
        try {
            $message = ControlMessage::fromJson($body, $limit);
        } catch (Throwable) {
            return response('', 400, $headers);
        }
        if ($message->kind !== ControlKind::Request || ! in_array($message->operation, [
            ControlOperation::Register, ControlOperation::Authenticate,
            ControlOperation::RotateCredentials, ControlOperation::RevokeInstance,
        ], true)) {
            return response('', 400, $headers);
        }
        try {
            $error = $credentials->handle($message, (string) $request->header('Authorization'));
        } catch (Throwable) {
            $error = ControlFailure::InternalError;
        }
        $reply = ['protocol_version' => '1', 'id' => bin2hex(random_bytes(16)), 'reply_to' => $message->id,
            'instance_id' => $message->instanceId, 'operation' => $message->operation->value,
            'kind' => $error ? 'failure' : 'success'];
        if ($error) {
            $reply['error'] = $error->value;
        }
        $status = match ($error) {
            null => 200,
            ControlFailure::Unauthenticated => 401,
            ControlFailure::RegistrationConflict => 409,
            ControlFailure::InternalError => 503,
            default => 422,
        };

        return response(ControlMessage::fromArray($reply)->toJson(), $status, $headers);
    }
}
