<?php
declare(strict_types=1);
namespace Otz\Feedback;

use League\OAuth2\Client\Provider\GenericProvider;

/**
 * GenericProvider da league/oauth2-client sem o parâmetro antigo "approval_prompt" (que ela acrescenta por
 * padrão e o Google não usa mais junto de "prompt"). Todo o resto (PKCE, state, troca do código) é da biblioteca.
 */
final class ProvedorOidc extends GenericProvider {
    protected function getAuthorizationParameters(array $options): array {
        $p = parent::getAuthorizationParameters($options);
        unset($p['approval_prompt']);
        return $p;
    }
}
