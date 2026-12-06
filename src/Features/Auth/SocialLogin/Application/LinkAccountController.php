<?php

namespace Features\Auth\SocialLogin\Application;

use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Features\Auth\Shared\Support\EmailCode;
use Features\Auth\Shared\Support\IdentityProof;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Authentication')]
class LinkAccountController
{
    public const string EMAIL_CODE_PURPOSE = 'social-link';

    /**
     * Proofs that do not prove an account while linking. A TOTP code alone is
     * not enough, and an e-mailed code only proves the account while its
     * current address is verified: after an e-mail change it would reach
     * whoever owns the new, unproven address.
     *
     * @return list<string>
     */
    public static function refusedProofs(User $user): array
    {
        return $user->hasVerifiedEmail()
            ? [IdentityProof::TOTP]
            : [IdentityProof::TOTP, IdentityProof::EMAIL_CODE];
    }

    /**
     * Link a Google or GitHub account to an existing account and sign in.
     *
     * Takes the `ticket` of a `link_required` callback and a proof that the
     * existing account belongs to the person. Answers like the callback:
     * `authenticated`, or `two_factor_required` when the account has 2FA and
     * the proof was not a passkey.
     *
     * @throws InvalidLinkTicketException
     * @throws ValidationException
     */
    public function link(LinkAccountRequest $request, IdentityProof $proofs, SocialSignIn $signIn): JsonResponse
    {
        ['user' => $user, 'account' => $account, 'jti' => $jti] = LinkTicket::read((string) $request->validated('ticket'));
        $proof = $request->proof();

        if (isset($proof['email_code']) && in_array(IdentityProof::EMAIL_CODE, self::refusedProofs($user), true)) {
            throw ValidationException::withMessages([
                'proof' => [__('We could not confirm that it is you.')],
            ]);
        }

        if (! $proofs->verify($user, $proof, self::EMAIL_CODE_PURPOSE)) {
            throw ValidationException::withMessages([
                'proof' => [__('We could not confirm that it is you.')],
            ]);
        }

        if (! LinkTicket::markUsed($jti)) {
            throw new InvalidLinkTicketException;
        }

        $result = $signIn->linkConfirmed($user, $account, byPasskey: isset($proof['passkey']));

        return SocialSignInResponse::make($result, $account->provider);
    }

    /**
     * E-mail a code to the existing account, to prove it while linking.
     *
     * @throws InvalidLinkTicketException
     */
    public function sendEmailCode(Request $request): JsonResponse
    {
        $request->validate(['ticket' => ['required', 'string', 'max:4000']]);

        ['user' => $user] = LinkTicket::read((string) $request->input('ticket'));

        if (in_array(IdentityProof::EMAIL_CODE, self::refusedProofs($user), true)) {
            throw ValidationException::withMessages([
                'ticket' => [__('Your e-mail address is not verified. Confirm with your password or a passkey.')],
            ]);
        }

        EmailCode::send($user, self::EMAIL_CODE_PURPOSE);

        return response()->json([
            'status' => 'success',
            'message' => __('We sent a code to your e-mail address.'),
        ], Response::HTTP_ACCEPTED);
    }
}
