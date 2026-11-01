<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Cliente;
use App\Models\LlaveAcceso;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Llaves de acceso (WebAuthn) con web-auth/webauthn-lib. La librería verifica las ceremonias (desafío, origen, RP ID,
 * firma, contador, verificación de usuario); acá se guardan los desafíos (un solo uso, 5 minutos) y las credenciales.
 * Siempre con verificación de usuario obligatoria (PIN, huella o rostro) y credenciales descubribles (ingreso sin
 * escribir el correo), sin atestación.
 */
class PasskeyService
{
    private const ES256 = -7;
    private const RS256 = -257;

    private ?SerializerInterface $serializer = null;

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            AttestationStatementSupportManager::create([new NoneAttestationStatementSupport()])
        ))->create();
    }

    private function ceremonias(): CeremonyStepManagerFactory
    {
        $f = new CeremonyStepManagerFactory();
        $f->setAllowedOrigins((array) config('passkeys.origenes'));

        return $f;
    }

    private function rpId(): string
    {
        return (string) config('passkeys.rp_id');
    }

    private function aJson(object $objeto): string
    {
        return $this->serializer()->serialize($objeto, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ]);
    }

    /** ID opaco de 32 bytes por cuenta (no es el correo ni el UID): lo guarda el autenticador junto a la llave. */
    private function userHandle(Cliente $cliente): string
    {
        return hash_hmac('sha256', 'passkey:'.$cliente->id, (string) config('app.key'), true);
    }

    /** @return array<string, mixed> opciones para navigator.credentials.create() */
    public function opcionesRegistro(Cliente $cliente): array
    {
        $existentes = LlaveAcceso::where('cliente_id', $cliente->id)->pluck('credential_id');
        if ($existentes->count() >= (int) config('passkeys.max_por_cuenta')) {
            throw new PasskeyException('Llegaste al máximo de llaves de acceso. Eliminá una para agregar otra.', 'maximo');
        }

        $opciones = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create((string) config('passkeys.rp_name'), $this->rpId()),
            user: PublicKeyCredentialUserEntity::create(
                (string) $cliente->email,
                $this->userHandle($cliente),
                (string) ($cliente->nombre ?: $cliente->username ?: $cliente->email),
            ),
            challenge: random_bytes(32),
            pubKeyCredParams: [PublicKeyCredentialParameters::createPk(self::ES256), PublicKeyCredentialParameters::createPk(self::RS256)],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $existentes->map(fn (string $id) => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, Base64UrlSafe::decodeNoPadding($id)
            ))->all(),
            timeout: 60000,
        );

        $json = $this->aJson($opciones);
        Cache::put("passkey:reg:{$cliente->id}", $json, (int) config('passkeys.segundos_desafio'));

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Verifica la respuesta del autenticador y guarda la llave. @param array<string, mixed> $credencial */
    public function registrar(Cliente $cliente, array $credencial, ?string $nombre): LlaveAcceso
    {
        $json = Cache::pull("passkey:reg:{$cliente->id}"); // un solo uso: un desafío no se reutiliza
        if (! is_string($json)) {
            throw new PasskeyException('La operación venció. Volvé a intentarlo.', 'desafio_vencido');
        }

        try {
            $publica = $this->serializer()->deserialize(json_encode($credencial, JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json');
            $respuesta = $publica->response;
            if (! $respuesta instanceof AuthenticatorAttestationResponse) {
                throw new \InvalidArgumentException('no es una atestación');
            }
            $opciones = $this->serializer()->deserialize($json, PublicKeyCredentialCreationOptions::class, 'json');
            $registro = AuthenticatorAttestationResponseValidator::create($this->ceremonias()->creationCeremony())
                ->check($respuesta, $opciones, $this->rpId());
        } catch (\Throwable $e) {
            throw new PasskeyException('No se pudo verificar la llave de acceso.', 'verificacion_'.class_basename($e));
        }

        $id = Base64UrlSafe::encodeUnpadded($registro->publicKeyCredentialId);
        if (LlaveAcceso::where('credential_id', $id)->exists()) {
            throw new PasskeyException('Esa llave de acceso ya está registrada.', 'duplicada');
        }

        return LlaveAcceso::create([
            'cliente_id' => $cliente->id,
            'nombre' => $nombre !== null && trim($nombre) !== '' ? trim($nombre) : 'Llave de acceso',
            'credential_id' => $id,
            'registro' => $this->aJson($registro),
        ]);
    }

    /** @return array{sesion: string, opciones: array<string, mixed>} opciones para navigator.credentials.get() */
    public function opcionesLogin(): array
    {
        $opciones = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->rpId(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: 60000,
        );

        $sesion = Str::random(40);
        $json = $this->aJson($opciones);
        Cache::put("passkey:login:{$sesion}", $json, (int) config('passkeys.segundos_desafio'));

        return ['sesion' => $sesion, 'opciones' => json_decode($json, true, 512, JSON_THROW_ON_ERROR)];
    }

    /**
     * Verifica la firma y devuelve la llave usada (ya con el contador y el último uso actualizados).
     *
     * @param array<string, mixed> $credencial
     */
    public function iniciarSesion(string $sesion, array $credencial): LlaveAcceso
    {
        $json = Cache::pull("passkey:login:{$sesion}");
        if (! is_string($json)) {
            throw new PasskeyException('La operación venció. Volvé a intentarlo.', 'desafio_vencido');
        }

        try {
            $publica = $this->serializer()->deserialize(json_encode($credencial, JSON_THROW_ON_ERROR), PublicKeyCredential::class, 'json');
            $respuesta = $publica->response;
            if (! $respuesta instanceof AuthenticatorAssertionResponse || $respuesta->userHandle === null) {
                throw new \InvalidArgumentException('no es una aserción con usuario');
            }
        } catch (\Throwable $e) {
            throw new PasskeyException('No se pudo verificar la llave de acceso.', 'formato_'.class_basename($e));
        }

        $llave = LlaveAcceso::where('credential_id', Base64UrlSafe::encodeUnpadded($publica->rawId))->first();
        if (! $llave) {
            throw new PasskeyException('No reconocemos esa llave de acceso.', 'llave_desconocida');
        }

        try {
            $registro = $this->serializer()->deserialize($llave->registro, CredentialRecord::class, 'json');
            $opciones = $this->serializer()->deserialize($json, PublicKeyCredentialRequestOptions::class, 'json');
            $actualizado = AuthenticatorAssertionResponseValidator::create($this->ceremonias()->requestCeremony())
                ->check($registro, $respuesta, $opciones, $this->rpId(), $respuesta->userHandle);
        } catch (\Throwable $e) {
            throw new PasskeyException('No se pudo verificar la llave de acceso.', 'verificacion_'.class_basename($e));
        }

        $llave->forceFill(['registro' => $this->aJson($actualizado), 'ultimo_uso_at' => now()])->save();

        return $llave;
    }
}
