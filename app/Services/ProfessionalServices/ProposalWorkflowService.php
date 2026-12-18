<?php

namespace App\Services\ProfessionalServices;

use App\Models\ProfessionalServiceLead;
use App\Models\ProfessionalServiceProposal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProposalWorkflowService
{
    /**
     * Create an immutable price/scope snapshot. Drafts are never customer-visible.
     *
     * @param array{title:string,scope_summary:string,currency:string,line_items:array<int,array{description:string,quantity:int,unit_amount:string|int|float}>,tax_amount?:string|int|float,valid_until?:\DateTimeInterface|string|null} $attributes
     */
    public function createDraft(ProfessionalServiceLead $lead, ?int $userId, array $attributes): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($lead, $userId, $attributes): ProfessionalServiceProposal {
            $lockedLead = ProfessionalServiceLead::query()->lockForUpdate()->findOrFail($lead->id);
            if (in_array($lockedLead->status, ['converted', 'lost'], true)) {
                throw ValidationException::withMessages(['lead' => 'A closed or converted lead cannot receive a new proposal.']);
            }

            $currency = $attributes['currency'] ?? null;
            $items = $attributes['line_items'] ?? null;
            $title = $attributes['title'] ?? null;
            $scope = $attributes['scope_summary'] ?? null;
            if (! is_string($title) || trim($title) === '' || mb_strlen(trim($title)) > 180
                || ! is_string($scope) || trim($scope) === '' || mb_strlen(trim($scope)) > 10000
                || ! is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1
                || ! is_array($items) || count($items) < 1 || count($items) > 50) {
                throw ValidationException::withMessages(['proposal' => 'A valid currency and between 1 and 50 line items are required.']);
            }

            $subtotal = 0;
            $snapshot = [];
            foreach ($items as $item) {
                if (! is_array($item) || ! is_string($item['description'] ?? null)
                    || trim($item['description']) === '' || mb_strlen(trim($item['description'])) > 500
                    || ! is_int($item['quantity'] ?? null) || $item['quantity'] < 1 || $item['quantity'] > 10000) {
                    throw ValidationException::withMessages(['line_items' => 'Each line needs a description and a quantity from 1 to 10,000.']);
                }

                $unitCents = $this->toCents($item['unit_amount'] ?? null);
                $lineCents = $unitCents * $item['quantity'];
                if ($lineCents > 999999999999 || $subtotal > 999999999999 - $lineCents) {
                    throw ValidationException::withMessages(['line_items' => 'Proposal amount exceeds the supported limit.']);
                }
                $subtotal += $lineCents;
                $snapshot[] = [
                    'description' => trim($item['description']),
                    'quantity' => $item['quantity'],
                    'unit_amount' => $this->fromCents($unitCents),
                    'line_total' => $this->fromCents($lineCents),
                ];
            }

            $tax = $this->toCents($attributes['tax_amount'] ?? '0');
            if ($tax > 999999999999 || $subtotal > 999999999999 - $tax) {
                throw ValidationException::withMessages(['tax_amount' => 'Proposal total exceeds the supported limit.']);
            }

            $revision = ((int) $lockedLead->proposals()->max('revision')) + 1;

            return $lockedLead->proposals()->create([
                'revision' => $revision,
                'created_by_user_id' => $userId,
                'title' => trim($title),
                'scope_summary' => trim($scope),
                'line_items' => $snapshot,
                'subtotal_amount' => $this->fromCents($subtotal),
                'tax_amount' => $this->fromCents($tax),
                'total_amount' => $this->fromCents($subtotal + $tax),
                'currency' => $currency,
                'status' => 'draft',
                'valid_until' => $attributes['valid_until'] ?? null,
            ]);
        });
    }

    public function approve(ProfessionalServiceProposal $proposal, int $userId): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal, $userId): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            $this->requireStatus($locked, 'draft');
            $this->ensureLeadIsOpen($locked);
            $locked->forceFill([
                'status' => 'approved',
                'approved_by_user_id' => $userId,
                'approved_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    public function markQueued(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            $this->requireStatus($locked, 'approved');
            $this->ensureLeadIsOpen($locked);
            if ($locked->valid_until !== null && $locked->valid_until->isPast()) {
                throw ValidationException::withMessages(['proposal' => 'An expired proposal cannot be queued.']);
            }
            $locked->forceFill(['status' => 'queued'])->save();
            $locked->lead()->lockForUpdate()->firstOrFail()->forceFill(['status' => 'proposal_pending'])->save();

            return $locked->refresh();
        });
    }

    public function markSent(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            if ($locked->status === 'sent') {
                return $locked;
            }
            if (! in_array($locked->status, ['queued', 'delivery_unknown'], true)) {
                $this->requireStatus($locked, 'queued');
            }

            $locked->forceFill(['status' => 'sent', 'sent_at' => $locked->sent_at ?? now()])->save();

            return $locked->refresh();
        });
    }

    public function confirmProviderAcceptance(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            if (! in_array($locked->status, ['queued', 'delivery_unknown', 'approved'], true)) {
                return $locked;
            }

            $locked->forceFill(['status' => 'sent', 'sent_at' => $locked->sent_at ?? now()])->save();

            return $locked->refresh();
        });
    }

    public function markDeliveryFailed(ProfessionalServiceProposal $proposal, bool $outcomeUnknown = false): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal, $outcomeUnknown): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            if (! in_array($locked->status, ['queued', 'delivery_unknown'], true)) {
                return $locked;
            }
            $expired = $locked->valid_until !== null && $locked->valid_until->isPast();
            $nextStatus = $outcomeUnknown ? 'delivery_unknown' : ($expired ? 'expired' : 'approved');
            $locked->forceFill(['status' => $nextStatus])->save();
            if (! $outcomeUnknown) {
                $lead = $locked->lead()->lockForUpdate()->firstOrFail();
                if ($lead->status === 'proposal_pending' && ! $this->hasCustomerVisibleProposal($lead)) {
                    $lead->forceFill(['status' => 'qualified'])->save();
                }
            }

            return $locked->refresh();
        });
    }

    public function accept(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return $this->customerDecision($proposal, 'accepted');
    }

    public function decline(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return $this->customerDecision($proposal, 'declined');
    }

    public function withdraw(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            if (! in_array($locked->status, ['draft', 'approved', 'sent'], true)) {
                throw ValidationException::withMessages(['proposal' => 'This proposal can no longer be withdrawn.']);
            }
            $wasSent = $locked->status === 'sent';
            $lead = $locked->lead()->lockForUpdate()->firstOrFail();
            $locked->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();
            if ($wasSent && $lead->status === 'proposal_pending' && ! $this->hasCustomerVisibleProposal($lead)) {
                $lead->forceFill(['status' => 'qualified'])->save();
            }

            return $locked->refresh();
        });
    }

    private function customerDecision(ProfessionalServiceProposal $proposal, string $decision): ProfessionalServiceProposal
    {
        return DB::transaction(function () use ($proposal, $decision): ProfessionalServiceProposal {
            $locked = $this->lockProposal($proposal);
            $this->requireStatus($locked, 'sent');
            $this->ensureLeadIsOpen($locked);
            if ($locked->valid_until !== null && $locked->valid_until->isPast()) {
                $locked->forceFill(['status' => 'expired'])->save();
                $lead = $locked->lead()->lockForUpdate()->firstOrFail();
                if (! $this->hasCustomerVisibleProposal($lead)) {
                    $lead->forceFill(['status' => 'qualified'])->save();
                }
                return $locked->refresh();
            }

            $timestampField = $decision === 'accepted' ? 'accepted_at' : 'declined_at';
            $locked->forceFill([
                'status' => $decision,
                $timestampField => now(),
            ])->save();

            $lead = $locked->lead()->lockForUpdate()->firstOrFail();
            if ($decision === 'accepted') {
                $lead->forceFill(['status' => 'converted', 'converted_at' => now()])->save();
            } elseif (! $this->hasCustomerVisibleProposal($lead)) {
                $lead->forceFill(['status' => 'qualified'])->save();
            }

            return $locked->refresh();
        });
    }

    private function lockProposal(ProfessionalServiceProposal $proposal): ProfessionalServiceProposal
    {
        return ProfessionalServiceProposal::query()->lockForUpdate()->findOrFail($proposal->id);
    }

    private function ensureLeadIsOpen(ProfessionalServiceProposal $proposal): void
    {
        $lead = $proposal->lead()->lockForUpdate()->firstOrFail();
        if (in_array($lead->status, ['converted', 'lost'], true)) {
            throw ValidationException::withMessages(['lead' => 'This lead is closed and its proposal cannot progress.']);
        }
    }

    private function hasCustomerVisibleProposal(ProfessionalServiceLead $lead): bool
    {
        return $lead->proposals()->whereIn('status', ['queued', 'sent', 'delivery_unknown'])->exists();
    }

    private function requireStatus(ProfessionalServiceProposal $proposal, string $status): void
    {
        if ($proposal->status !== $status) {
            throw ValidationException::withMessages(['proposal' => 'Invalid proposal state transition.']);
        }
    }

    private function toCents(mixed $amount): int
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || preg_match('/^(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?$/', (string) $amount) !== 1) {
            throw ValidationException::withMessages(['amount' => 'Amounts must be non-negative with up to two decimal places.']);
        }

        [$whole, $fraction] = array_pad(explode('.', (string) $amount, 2), 2, '');
        return ((int) $whole * 100) + (int) str_pad($fraction, 2, '0');
    }

    private function fromCents(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0');
    }
}
