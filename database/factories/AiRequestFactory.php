<?php

namespace Database\Factories;

use App\Enums\AiRequestStatus;
use App\Enums\AiRequestType;
use App\Models\AiRequest;
use App\Models\Household;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AiRequest>
 */
class AiRequestFactory extends Factory
{
    protected $model = AiRequest::class;

    public function definition(): array
    {
        return [
            'household_id' => Household::factory(),
            'type' => AiRequestType::SchoolMenu,
            'status' => AiRequestStatus::Pending,
            'payload' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function completed(array $result): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => AiRequestStatus::Completed,
            'result' => $result,
        ]);
    }
}
