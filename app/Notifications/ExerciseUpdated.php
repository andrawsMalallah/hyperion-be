<?php

namespace App\Notifications;

use App\Models\Exercise;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ExerciseUpdated extends Notification
{
    use Queueable;

    private const FIELD_LABELS = [
        'name' => 'Name',
        'target_muscle_group' => 'Muscle group',
        'mechanics_type' => 'Mechanics',
        'measurement_type' => 'Measured',
    ];

    /**
     * @param  array<string, array{0: string, 1: string}>  $changes  field => [old value, new value]
     */
    public function __construct(public Exercise $exercise, public array $changes) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Your contributed exercise was updated')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('An admin updated your contributed exercise "'.$this->exercise->name.'":');

        foreach ($this->changes as $field => [$oldValue, $newValue]) {
            $message->line(self::FIELD_LABELS[$field].': '.$oldValue.' → '.$newValue);
        }

        return $message->line('Thanks for helping build the exercise library.');
    }
}
