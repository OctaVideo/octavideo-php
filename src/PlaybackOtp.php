<?php

declare(strict_types=1);

namespace OctaVideo;

use OctaVideo\Internal\Json;

/**
 * A playback OTP: put it in the embed URL for one viewer (`$octa->embedUrl($otp)`).
 */
final class PlaybackOtp implements \JsonSerializable
{
    public function __construct(
        public readonly string $otp,
        public readonly string $videoId,
        public readonly \DateTimeImmutable $expiresAt,
    ) {
    }

    /** @return array{otp: string, videoId: string, expiresAt: string} */
    public function jsonSerialize(): array
    {
        return ['otp' => $this->otp, 'videoId' => $this->videoId, 'expiresAt' => Json::date($this->expiresAt)];
    }
}
