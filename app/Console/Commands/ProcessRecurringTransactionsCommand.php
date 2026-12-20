<?php

namespace App\Console\Commands;

use App\Jobs\SendFcmNotificationJob;
use App\Models\Family;
use App\Models\RecurringTransaction;
use App\Models\Transaction;
use App\Services\FamilyCache;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessRecurringTransactionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'recurring:process';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process active recurring transaction schedules and generate due transactions with duplicate prevention';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $today = now()->toDateString();
        $this->info("Processing due recurring transactions for date [{$today}]...");

        $dueRecurringIds = RecurringTransaction::query()
            ->where('status', 'active')
            ->whereDate('next_due_date', '<=', $today)
            ->pluck('id');

        $generatedCount = 0;
        $skippedCount = 0;

        foreach ($dueRecurringIds as $recurringId) {
            try {
                $generatedFamilyId = null;

                DB::transaction(function () use ($recurringId, $today, &$generatedCount, &$skippedCount, &$generatedFamilyId) {
                    $recurring = RecurringTransaction::lockForUpdate()->find($recurringId);

                    if (! $recurring || $recurring->status !== 'active') {
                        return;
                    }

                    $dueDate = (is_numeric($recurring->next_due_date)
                        ? Carbon::createFromTimestamp((int) $recurring->next_due_date)
                        : Carbon::parse($recurring->next_due_date))->toDateString();

                    if ($dueDate > $today) {
                        return;
                    }

                    // Duplicate prevention: check if a transaction for this recurring template on this due date already exists
                    $exists = Transaction::where('recurring_transaction_id', $recurring->id)
                        ->whereDate('date', $dueDate)
                        ->exists();

                    if (! $exists) {
                        try {
                            Transaction::create([
                                'family_id' => $recurring->family_id,
                                'user_id' => $recurring->user_id,
                                'category_id' => $recurring->category_id,
                                'recurring_transaction_id' => $recurring->id,
                                'type' => $recurring->type,
                                'amount' => $recurring->amount,
                                'date' => $dueDate,
                                'note' => $recurring->note ? "{$recurring->note} (Recurring)" : 'Recurring '.ucfirst($recurring->type),
                                'payment_method' => $recurring->payment_method,
                                'visibility' => $recurring->visibility,
                            ]);
                            $generatedCount++;
                            $generatedFamilyId = $recurring->family_id;

                            $recipientIds = [$recurring->user_id];

                            if ($recurring->visibility === 'shared') {
                                $family = Family::find($recurring->family_id);

                                if ($family) {
                                    $recipientIds = $family->users()->pluck('users.id')->all();
                                }
                            }

                            $label = $recurring->note ?: 'Recurring '.ucfirst($recurring->type);
                            SendFcmNotificationJob::sendToUsers(
                                $recipientIds,
                                'Recurring Transaction',
                                "{$label} was automatically recorded",
                                [
                                    'type' => 'recurring',
                                    'screen' => 'RecurringTransactions',
                                ]
                            );
                        } catch (UniqueConstraintViolationException) {
                            $skippedCount++;
                        }
                    } else {
                        $skippedCount++;
                    }

                    // Calculate next cycle
                    $nextDue = $recurring->calculateNextDueDate($dueDate);

                    $endDate = $recurring->end_date
                        ? (is_numeric($recurring->end_date)
                            ? Carbon::createFromTimestamp((int) $recurring->end_date)
                            : Carbon::parse($recurring->end_date))->toDateString()
                        : null;

                    $isCompleted = $endDate && $nextDue->toDateString() > $endDate;

                    $recurring->update([
                        'last_generated_at' => now(),
                        'next_due_date' => $nextDue->toDateString(),
                        'status' => $isCompleted ? 'completed' : 'active',
                    ]);
                });

                if ($generatedFamilyId !== null) {
                    FamilyCache::bump($generatedFamilyId);
                }
            } catch (Throwable $e) {
                Log::error("Failed processing recurring transaction [{$recurringId}]: ".$e->getMessage());
                $this->error("Error processing recurring transaction ID {$recurringId}: {$e->getMessage()}");
            }
        }

        $this->info("Completed recurring processing: [{$generatedCount}] generated, [{$skippedCount}] duplicate/skipped.");

        return self::SUCCESS;
    }
}
