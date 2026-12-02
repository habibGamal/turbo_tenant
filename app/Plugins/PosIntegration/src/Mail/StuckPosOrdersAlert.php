<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * @phpstan-type StuckOrderRow array{
 *     tenant_id: string,
 *     domain: string,
 *     order_id: int,
 *     order_number: string,
 *     branch_name: string,
 *     customer_name: string,
 *     customer_phone: string|null,
 *     total: float,
 *     created_at: string,
 *     minutes_waiting: int,
 *     pos_status_label: string,
 *     last_error: string|null,
 *     admin_url: string|null,
 * }
 * @phpstan-type StoreStuckGroup array{
 *     tenant_id: string,
 *     domain: string,
 *     orders: list<StuckOrderRow>,
 * }
 */
final class StuckPosOrdersAlert extends Mailable
{
    /**
     * @param  list<StoreStuckGroup>  $groups
     */
    public function __construct(
        private readonly array $groups,
        private readonly int $thresholdMinutes,
        private readonly int $totalCount,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "تنبيه: {$this->totalCount} طلب لم يصل إلى نقطة البيع منذ أكثر من {$this->thresholdMinutes} دقيقة",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'pos-integration::mail.stuck-pos-orders',
            with: [
                'groups' => $this->groups,
                'thresholdMinutes' => $this->thresholdMinutes,
                'totalCount' => $this->totalCount,
            ],
        );
    }
}
