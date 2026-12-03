<?php

namespace App\Catalog;

use App\Integration\StockCatalog;
use App\Integration\StockSynchronizer;
use App\Repository\OperationsRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;

final readonly class CsvStock implements StockCatalog, StockSynchronizer
{
    private const SOURCE = 'stock.path';
    private const IMPORT = 'stock.import';
    private const DETAIL_FIELDS = ['cross_reference', 'oem', 'web_code', 'vehicle', 'vehicle_years', 'family'];
    private const ITEM_COLUMNS = 'reference, brand, label, price_minor AS priceMinor, currency, quantity,
        cross_reference AS crossReference, oem, web_code AS webCode, vehicle, vehicle_years AS vehicleYears, family';

    public function __construct(private Connection $db, private OperationsRepository $operations) {}

    public function savePath(string $path): void
    {
        if (!preg_match('~^(?:[a-z]:[/\\\\]|/(?!/))~i', $path) || str_contains($path, "\0")
            || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'csv') {
            throw new \DomainException('Indiquez le chemin absolu d’un fichier CSV sur le serveur.');
        }
        $this->operations->saveSetting(self::SOURCE, $path, 'Chemin du fichier CSV du catalogue');
    }

    public function status(): array
    {
        $import = $this->lastImport();

        return [
            'path' => $this->operations->setting(self::SOURCE) ?? '',
            'importedPath' => $import['path'] ?? null,
            'importedAt' => $import['at'] ?? null,
            'count' => $import['count'] ?? 0,
        ];
    }

    public function synchronize(): void
    {
        $this->db->transactional(function (): void {
            $path = $this->operations->setting(self::SOURCE, lock: true);
            $file = $path === null ? false : realpath($path);
            if ($file === false || !is_file($file) || !is_readable($file) || false === ($stream = @fopen($file, 'rb'))) {
                throw new \DomainException('Le fichier CSV enregistré est introuvable ou illisible par PHP.');
            }
            try {
                $firstLine = fgets($stream);
                if ($firstLine === false) {
                    throw new \DomainException('Le fichier CSV est vide.');
                }
                $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
                [$delimiter, $columns] = $this->columns($firstLine);
                $this->db->executeStatement('DELETE FROM stock_item');

                $count = 0;
                $line = 1;
                $batch = [];
                $first = 2;
                while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                    ++$line;
                    if ($row === [null]) {
                        continue;
                    }
                    if (!$batch) {
                        $first = $line;
                    }
                    $batch[] = $this->item($row, $columns, $line);
                    ++$count;
                    if (count($batch) === 200) {
                        $this->insert($batch, $first, $line);
                        $batch = [];
                    }
                }
                if (!feof($stream)) {
                    throw new \DomainException('La lecture du fichier CSV a été interrompue.');
                }
                if ($batch) {
                    $this->insert($batch, $first, $line);
                }
                $this->operations->saveSetting(self::IMPORT,
                    json_encode(['path' => $path, 'count' => $count, 'at' => gmdate('Y-m-d H:i:s')], JSON_THROW_ON_ERROR),
                    'Dernier import réussi du catalogue',
                );
            } finally {
                fclose($stream);
            }
        });
    }

    public function search(string $query): iterable
    {
        return $this->matchingItems($query, 8, 0);
    }

    public function preview(string $query, int $page): array
    {
        $limit = 7;
        $offset = ($page - 1) * $limit;
        $rows = $query === '' ? $this->db->fetchAllAssociative(
            'SELECT '.self::ITEM_COLUMNS.' FROM stock_item ORDER BY reference, brand LIMIT ? OFFSET ?',
            [$limit + 1, $offset], [ParameterType::INTEGER, ParameterType::INTEGER],
        ) : $this->matchingItems($query, $limit + 1, $offset);

        return ['rows' => array_slice($rows, 0, $limit), 'more' => count($rows) > $limit];
    }

    private function matchingItems(string $query, int $limit, int $offset): array
    {
        preg_match_all('/[\pL\pN]+(?:[._-][\pL\pN]+)*/u', mb_strtolower($query), $matches);
        $stop = ['de', 'du', 'des', 'le', 'la', 'les', 'un', 'une', 'et', 'en', 'pour', 'avec', 'sur', 'est', 'vous', 'mon', 'ma', 'me', 'par', 'prix', 'pièce', 'pièces', 'stock', 'bonjour', 'merci', 'cherche', 'avez', 'référence', 'disponible'];
        $terms = array_slice(array_values(array_unique(array_filter($matches[0] ?? [], static fn (string $word): bool =>
            mb_strlen($word) >= 2 && mb_strlen($word) <= 100 && !in_array($word, $stop, true),
        ))), 0, 12);
        if (!$terms) {
            return [];
        }

        $exact = implode(',', array_fill(0, count($terms), '?'));
        $clause = "CASE WHEN CONCAT_WS(' ', reference, brand, label, cross_reference, oem, web_code, vehicle, vehicle_years, family)
                         LIKE ? ESCAPE '!' THEN 1 ELSE 0 END";
        $score = implode(' + ', array_fill(0, count($terms), $clause));

        return $this->db->fetchAllAssociative(
            'SELECT '.self::ITEM_COLUMNS.",
                    CASE WHEN reference IN ($exact) OR oem IN ($exact) OR cross_reference IN ($exact) OR web_code IN ($exact)
                         THEN 100 ELSE 0 END + $score AS relevance
             FROM stock_item HAVING relevance > 0 ORDER BY relevance DESC, reference, brand LIMIT $limit OFFSET $offset",
            array_merge($terms, $terms, $terms, $terms, array_map(static fn (string $term): string => '%'.str_replace('_', '!_', $term).'%', $terms)),
        );
    }

    public function lastSuccessfulSync(): ?\DateTimeImmutable
    {
        $at = $this->lastImport()['at'] ?? null;

        return $at === null ? null : new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
    }

    private function lastImport(): array
    {
        $value = $this->operations->setting(self::IMPORT);

        return $value === null ? [] : json_decode($value, true, 16, JSON_THROW_ON_ERROR);
    }

    private function columns(string $line): array
    {
        $aliases = [
            'reference' => ['reference', 'ref', 'sku', 'codearticle', 'referencearticle', 'refarticle', 'productreference', 'partnumber'],
            'label' => ['designation', 'libelle', 'nom', 'name', 'label', 'produit', 'description', 'productname', 'intitule', 'nomduproduit', 'descomclear'],
            'brand' => ['marque', 'brand', 'fabricant', 'manufacturer', 'xxmarque'],
            'price' => ['prix', 'price', 'prixttc', 'unitprice', 'prixvente', 'prixdevente', 'prixunitaire', 'salepricevatincluded'],
            'quantity' => ['stock', 'quantite', 'qty', 'quantity', 'quantitestock', 'stockqty', 'quantitedisponible', 'qte', 'realstock'],
            'currency' => ['devise', 'currency'],
            'cross_reference' => ['xxcorrespondance'],
            'oem' => ['xxoem'],
            'web_code' => ['xxcodeweb'],
            'vehicle' => ['xxvehicule'],
            'vehicle_years' => ['xxannee'],
            'family' => ['familyname'],
        ];
        foreach ([';', ',', "\t"] as $delimiter) {
            $map = [];
            $id = null;
            foreach (str_getcsv($line, $delimiter, '"', '') as $index => $column) {
                $column = mb_strtolower($this->encoding($column ?? ''));
                $column = strtr($column, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'û' => 'u']);
                $column = preg_replace('/[^a-z0-9]/', '', $column);
                if ($column === 'id') {
                    $id ??= $index;
                }
                foreach ($aliases as $field => $names) {
                    if (in_array($column, $names, true)) {
                        $map[$field] ??= $index;
                    }
                }
            }
            $map['reference'] ??= $id;
            if (isset($map['reference'], $map['label'], $map['price'], $map['quantity'])) {
                return [$delimiter, $map];
            }
        }

        throw new \DomainException('Colonnes CSV manquantes. Utilisez Id, DesComClear, SalePriceVatIncluded et RealStock, ou les en-têtes référence, désignation, prix et quantité.');
    }

    private function item(array $row, array $columns, int $line): array
    {
        $values = [];
        foreach ($columns as $field => $index) {
            $values[$field] = trim($this->encoding($row[$index] ?? ''));
        }
        $brand = $values['brand'] ?? '';
        $currency = strtoupper(($values['currency'] ?? '') ?: 'MAD');
        $amount = str_replace([' ', "\u{00A0}", "\u{202F}", ','], ['', '', '', '.'], $values['price']);
        $details = [];
        foreach (self::DETAIL_FIELDS as $field) {
            $value = $values[$field] ?? '';
            if (mb_strlen($value) > 100) {
                throw new \DomainException('Information de catalogue trop longue à l’enregistrement CSV '.$line.'.');
            }
            $details[] = $value === '' ? null : $value;
        }
        if ($values['reference'] === '' || $values['label'] === '' || mb_strlen($values['reference']) > 100
            || mb_strlen($brand) > 100 || strlen($values['label']) > 65535 || !preg_match('/^[A-Z]{3}$/D', $currency)
            || !preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/D', $amount, $price)
            || !preg_match('/^-?\d{1,10}$/D', $values['quantity'])
            || str_contains(implode($values), "\0")) {
            throw new \DomainException('Enregistrement CSV '.$line.' invalide. Vérifiez la référence, la désignation, le prix et la quantité.');
        }
        $minor = (int) $price[1] * 100 + (int) str_pad($price[2] ?? '', 2, '0');
        $quantity = (int) $values['quantity'];
        if ($minor > 2147483647 || $quantity < -2147483648 || $quantity > 2147483647) {
            throw new \DomainException('Prix ou quantité hors limites à l’enregistrement CSV '.$line.'.');
        }

        return [$values['reference'], $brand, $values['label'], $minor, $currency, $quantity, ...$details];
    }

    private function encoding(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private function insert(array $batch, int $first, int $last): void
    {
        $columns = ['reference', 'brand', 'label', 'price_minor', 'currency', 'quantity', ...self::DETAIL_FIELDS];
        $row = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        try {
            $this->db->executeStatement(
                'INSERT INTO stock_item ('.implode(', ', $columns).') VALUES '.implode(',', array_fill(0, count($batch), $row)),
                array_merge(...$batch),
            );
        } catch (UniqueConstraintViolationException) {
            throw new \DomainException(sprintf('Référence et marque en double. Vérifiez les enregistrements CSV %d à %d.', $first, $last));
        }
    }
}
