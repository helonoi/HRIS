<?php

namespace Tests\Arch\Support;

use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Widgets\Widget;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionClass;

/**
 * Apakah halaman atau widget Filament membatasi aksesnya sendiri. Filament 5 mengizinkan semua pengguna panel
 * lewat canAccess() halaman dan canView() widget.
 *
 * Class ditentukan dari pewarisan, bukan nama atau folder. Halaman resource dilewati karena aksesnya mengikuti
 * policy resource. SimplePage (termasuk Login) bukan turunan Filament\Pages\Page dan tidak memanggil canAccess().
 *
 * Yang dianggap tidak membatasi: method bawaan paket (juga lewat trait paket), badan kosong, dan satu `return` yang
 * nilainya selalu benar tanpa menjalankan apa pun (konstanta, operator atasnya, arrow yang langsung dipanggil, dan
 * panggilan ke method induk yang juga tidak membatasi). Logika lain tidak dinilai, misalnya `if (true)`, variabel,
 * konstanta class, method bantu, closure biasa, atau `return true` sesudah pernyataan lain.
 */
final class PanelAccess
{
    private const METHODS = [Page::class => 'canAccess', Widget::class => 'canView'];

    /** @return list<string> */
    public static function classesIn(string $directory): array
    {
        $classes = [];

        foreach (SourceScanner::phpFiles($directory) as $file) {
            $statements = SourceScanner::parse((string) file_get_contents($file));

            foreach ((new NodeFinder)->findInstanceOf($statements, Node\Stmt\Class_::class) as $class) {
                if ($class->namespacedName !== null) {
                    $classes[] = $class->namespacedName->toString();
                }
            }
        }

        return $classes;
    }

    /**
     * Temuan di luar pengecualian, ditambah pengecualian yang sudah tidak cocok.
     *
     * @param  list<string>  $classes
     * @param  list<string>  $exceptions
     * @return list<string>
     */
    public static function report(array $classes, array $exceptions): array
    {
        $violations = self::violations($classes);
        $report = array_values(array_diff_key($violations, array_flip($exceptions)));

        foreach (array_diff($exceptions, array_keys($violations)) as $class) {
            $report[] = "{$class} ada di daftar pengecualian tetapi tidak melanggar, hapus dari daftar";
        }

        return $report;
    }

    /** @return array<string, string> nama class => pesan */
    public static function violations(array $classes): array
    {
        $violations = [];

        foreach ($classes as $class) {
            // Class yang tidak bisa dimuat tidak bisa diperiksa, jadi jangan dilewati diam-diam.
            if (! class_exists($class)) {
                $violations[$class] = "{$class} tidak bisa dimuat dari namanya, jadi aksesnya tidak bisa diperiksa";

                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isSubclassOf(ResourcePage::class)) {
                continue;
            }

            foreach (self::METHODS as $base => $method) {
                if ($reflection->isSubclassOf($base) && ! $reflection->isAbstract() && ! self::restricts($reflection, $method)) {
                    $violations[$class] = "{$class} belum membatasi akses: tulis {$method}() yang memeriksa hak pengguna";
                }
            }
        }

        return $violations;
    }

    /** @param  ReflectionClass<object>  $class */
    private static function restricts(ReflectionClass $class, string $name): bool
    {
        $method = $class->getMethod($name);
        $file = (string) $method->getFileName();

        // Hanya kode kita yang dihitung. tests/ ikut agar contoh di PanelAccessTest bisa diperiksa.
        if (preg_match('#^(app|tests)/#', SourceScanner::relative($file)) !== 1) {
            return false;
        }

        $nodes = (new NodeFinder)->find(
            SourceScanner::parse((string) file_get_contents($file)),
            fn (Node $node) => $node instanceof Node\Stmt\ClassMethod
                && $node->getStartLine() <= $method->getStartLine() && $node->getEndLine() >= $method->getStartLine(),
        );
        /** @var Node\Stmt\ClassMethod $node */
        $node = end($nodes);
        $statements = array_values(array_filter($node->stmts ?? [], fn (Node\Stmt $statement) => ! $statement instanceof Node\Stmt\Nop));

        if ($statements === []) {
            return false;
        }

        if (! $statements[0] instanceof Node\Stmt\Return_) {
            return true;
        }

        // Untuk method dari trait, induknya adalah induk class yang memakai trait itu.
        $parent = $method->getDeclaringClass()->getParentClass();

        $evaluator = new ConstExprEvaluator(function (Node\Expr $expr) use (&$evaluator, $parent, $name): mixed {
            if ($expr instanceof Node\Expr\FuncCall && $expr->name instanceof Node\Expr\ArrowFunction) {
                return $evaluator->evaluateSilently($expr->name->expr);
            }

            // parent::canAccess(), atau menyebut nama class induknya.
            if ($parent !== false && $expr instanceof Node\Expr\StaticCall && $expr->class instanceof Node\Name
                && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === strtolower($name)) {
                $target = $expr->class->toLowerString() === 'parent' ? $parent->getName() : $expr->class->toString();

                if (is_a($parent->getName(), $target, true) && ! self::restricts(new ReflectionClass($target), $name)) {
                    return true;
                }
            }

            throw new ConstExprEvaluationException('Bukan nilai tetap');
        });

        try {
            return ! $evaluator->evaluateSilently($statements[0]->expr ?? new Node\Expr\ConstFetch(new Node\Name('null')));
        } catch (ConstExprEvaluationException) {
            return true;
        }
    }
}
