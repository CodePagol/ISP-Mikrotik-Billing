<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('customers_infos')) {
            Schema::table('customers_infos', function (Blueprint $table) {
                if (! Schema::hasIndex('customers_infos', 'customers_infos_status_deleted_at_index')) {
                    $table->index(['status', 'deleted_at'], 'customers_infos_status_deleted_at_index');
                }
                if (! Schema::hasIndex('customers_infos', 'customers_infos_customer_name_index')) {
                    $table->index('customer_name', 'customers_infos_customer_name_index');
                }
                if (! Schema::hasIndex('customers_infos', 'customers_infos_mobile_index')) {
                    $table->index('mobile', 'customers_infos_mobile_index');
                }
            });
        }

        if (Schema::hasTable('p_p_p_secrets')) {
            Schema::table('p_p_p_secrets', function (Blueprint $table) {
                if (! Schema::hasIndex('p_p_p_secrets', 'p_p_p_secrets_router_status_index')) {
                    $table->index(['router_name', 'status'], 'p_p_p_secrets_router_status_index');
                }
                if (! Schema::hasIndex('p_p_p_secrets', 'p_p_p_secrets_username_index')) {
                    $table->index('username', 'p_p_p_secrets_username_index');
                }
            });
        }

        if (Schema::hasTable('billing_infos')) {
            Schema::table('billing_infos', function (Blueprint $table) {
                if (! Schema::hasIndex('billing_infos', 'billing_infos_paid_amount_index')) {
                    $table->index('paid_amount', 'billing_infos_paid_amount_index');
                }
                if (! Schema::hasIndex('billing_infos', 'billing_infos_auto_disable_date_index')) {
                    $table->index('auto_disable_date', 'billing_infos_auto_disable_date_index');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('customers_infos')) {
            Schema::table('customers_infos', function (Blueprint $table) {
                if (Schema::hasIndex('customers_infos', 'customers_infos_status_deleted_at_index')) {
                    $table->dropIndex('customers_infos_status_deleted_at_index');
                }
                if (Schema::hasIndex('customers_infos', 'customers_infos_customer_name_index')) {
                    $table->dropIndex('customers_infos_customer_name_index');
                }
                if (Schema::hasIndex('customers_infos', 'customers_infos_mobile_index')) {
                    $table->dropIndex('customers_infos_mobile_index');
                }
            });
        }

        if (Schema::hasTable('p_p_p_secrets')) {
            Schema::table('p_p_p_secrets', function (Blueprint $table) {
                if (Schema::hasIndex('p_p_p_secrets', 'p_p_p_secrets_router_status_index')) {
                    $table->dropIndex('p_p_p_secrets_router_status_index');
                }
                if (Schema::hasIndex('p_p_p_secrets', 'p_p_p_secrets_username_index')) {
                    $table->dropIndex('p_p_p_secrets_username_index');
                }
            });
        }

        if (Schema::hasTable('billing_infos')) {
            Schema::table('billing_infos', function (Blueprint $table) {
                if (Schema::hasIndex('billing_infos', 'billing_infos_paid_amount_index')) {
                    $table->dropIndex('billing_infos_paid_amount_index');
                }
                if (Schema::hasIndex('billing_infos', 'billing_infos_auto_disable_date_index')) {
                    $table->dropIndex('billing_infos_auto_disable_date_index');
                }
            });
        }
    }
};
