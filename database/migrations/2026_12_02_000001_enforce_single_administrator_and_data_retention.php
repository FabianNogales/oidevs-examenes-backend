<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Core records are never physically deleted: they are deactivated. Maintenance
     * commands that must delete (demo cleanup) opt in with SET LOCAL eida.allow_delete = 'on'.
     */
    private const PROTECTED_TABLES = [
        'users', 'students', 'teachers', 'roles', 'role_user', 'careers', 'subjects', 'academic_terms',
        'course_offerings', 'enrollments', 'rooms', 'buildings', 'exams', 'exam_entries', 'exam_eligibilities',
        'exam_collaborators', 'special_cases', 'infractions', 'expulsions', 'discipline_cases',
    ];

    /** Foreign keys that used ON DELETE CASCADE; dependants must be handled explicitly instead. */
    private const CASCADE_KEYS = [
        ['exam_rooms', 'exam_id', 'exams'],
        ['stored_images', 'student_id', 'students'],
        ['stored_images', 'news_id', 'portal_news'],
        ['student_qr_tokens', 'subject_id', 'subjects'],
    ];

    public function up(): void
    {
        $this->assertSingleAdministrator();

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION eida_single_administrator() RETURNS trigger AS $$
            BEGIN
                IF NEW.status = 'ACTIVE' AND EXISTS (SELECT 1 FROM roles WHERE id = NEW.role_id AND name = 'ADMINISTRADOR') THEN
                    PERFORM pg_advisory_xact_lock(hashtext('eida_single_administrator'));
                    IF EXISTS (
                        SELECT 1 FROM role_user ru JOIN roles r ON r.id = ru.role_id
                        WHERE r.name = 'ADMINISTRADOR' AND ru.status = 'ACTIVE' AND ru.user_id <> NEW.user_id
                    ) THEN
                        RAISE EXCEPTION 'El rol de administrador solo puede asignarse a un usuario.'
                            USING ERRCODE = 'unique_violation', CONSTRAINT = 'role_user_single_administrator';
                    END IF;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS role_user_single_administrator ON role_user;
            CREATE TRIGGER role_user_single_administrator BEFORE INSERT OR UPDATE ON role_user
                FOR EACH ROW EXECUTE FUNCTION eida_single_administrator();

            CREATE OR REPLACE FUNCTION eida_prevent_delete() RETURNS trigger AS $$
            BEGIN
                IF COALESCE(current_setting('eida.allow_delete', true), '') = 'on' THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'Los registros de % no se eliminan; deben desactivarse.', TG_TABLE_NAME
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql;
            SQL);

        foreach (self::PROTECTED_TABLES as $table) {
            if (! $this->tableExists($table)) {
                continue;
            }
            DB::unprepared("DROP TRIGGER IF EXISTS {$table}_prevent_delete ON {$table};
                CREATE TRIGGER {$table}_prevent_delete BEFORE DELETE ON {$table}
                FOR EACH ROW EXECUTE FUNCTION eida_prevent_delete();");
        }

        foreach (self::CASCADE_KEYS as [$table, $column, $parent]) {
            $this->replaceForeignKey($table, $column, $parent, 'RESTRICT');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        foreach (self::CASCADE_KEYS as [$table, $column, $parent]) {
            $this->replaceForeignKey($table, $column, $parent, 'CASCADE');
        }
        foreach (self::PROTECTED_TABLES as $table) {
            if ($this->tableExists($table)) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_prevent_delete ON {$table};");
            }
        }
        DB::unprepared('DROP TRIGGER IF EXISTS role_user_single_administrator ON role_user;
            DROP FUNCTION IF EXISTS eida_single_administrator();
            DROP FUNCTION IF EXISTS eida_prevent_delete();');
    }

    private function assertSingleAdministrator(): void
    {
        $admins = DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->join('users', 'users.id', '=', 'role_user.user_id')
            ->where('roles.name', 'ADMINISTRADOR')->where('role_user.status', 'ACTIVE')
            ->orderBy('users.id')->get(['users.id', 'users.email']);

        if ($admins->count() > 1) {
            throw new RuntimeException('Hay '.$admins->count().' usuarios con el rol ADMINISTRADOR activo ('
                .$admins->map(fn ($admin) => "#{$admin->id} {$admin->email}")->implode(', ')
                .'). Deja solo uno (desactiva el rol en role_user de los demás) y vuelve a ejecutar las migraciones.');
        }
    }

    private function replaceForeignKey(string $table, string $column, string $parent, string $action): void
    {
        if (! $this->tableExists($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }
        $constraints = DB::select(<<<'SQL'
            SELECT con.conname FROM pg_constraint con
            JOIN pg_class rel ON rel.oid = con.conrelid
            JOIN pg_attribute att ON att.attrelid = con.conrelid AND att.attnum = ANY (con.conkey)
            WHERE con.contype = 'f' AND rel.relname = ? AND att.attname = ? AND rel.relnamespace = to_regnamespace(current_schema())
            SQL, [$table, $column]);
        foreach ($constraints as $constraint) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT \"{$constraint->conname}\"");
        }
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_{$column}_foreign FOREIGN KEY ({$column})
            REFERENCES {$parent} (id) ON DELETE {$action}");
    }

    private function tableExists(string $table): bool
    {
        return DB::selectOne('SELECT to_regclass(?) AS name', [$table])->name !== null;
    }
};
