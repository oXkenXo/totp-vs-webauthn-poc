<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Helper data moves from one flat template to {salt, check, templates: [...]}, so an account can
     * hold one template per condition (e.g. with and without glasses) that all lock the same secret.
     * Existing enrollments become a single template labelled "default".
     */
    public function up(): void
    {
        $this->rewrite(function (array $helper): ?array {
            if (isset($helper['templates'])) {
                return null;
            }

            $salt = $helper['salt'] ?? null;
            $check = $helper['check'] ?? null;
            unset($helper['salt'], $helper['check']);

            return ['salt' => $salt, 'check' => $check, 'templates' => [['label' => 'default'] + $helper]];
        });
    }

    /**
     * Reverse the migrations. Only the first template survives.
     */
    public function down(): void
    {
        $this->rewrite(function (array $helper): ?array {
            if (! isset($helper['templates'])) {
                return null;
            }

            $template = $helper['templates'][0];
            unset($template['label']);

            return $template + ['salt' => $helper['salt'], 'check' => $helper['check']];
        });
    }

    /**
     * @param  callable(array): ?array  $transform  Returns the new helper data, or null to leave the row as is.
     */
    private function rewrite(callable $transform): void
    {
        DB::table('periocular_credentials')->orderBy('id')->each(function (object $row) use ($transform): void {
            $helper = $transform(json_decode($row->helper_data, true));

            if ($helper !== null) {
                DB::table('periocular_credentials')->where('id', $row->id)->update(['helper_data' => json_encode($helper)]);
            }
        });
    }
};
