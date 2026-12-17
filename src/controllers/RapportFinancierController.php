<?php

require_once __DIR__ . '/../models/AnneeAcademique.php';
require_once __DIR__ . '/../models/Classe.php';
require_once __DIR__ . '/../models/FinancialStatusService.php';
require_once __DIR__ . '/../models/FinanceService.php';
require_once __DIR__ . '/../models/Inscription.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../core/View.php';

class RapportFinancierController {

    private function checkAccess($action = 'view_reports', $resource = 'finance') {
        if (!Auth::can($action, $resource)) {
            if (PHP_SAPI === 'cli') {
                throw new Exception("FORBIDDEN");
            }
            http_response_code(403);
            View::render('errors/403');
            exit();
        }
    }

    public function index() {
        $this->checkAccess('view_reports', 'finance');
        $lycee_id = Auth::getLyceeId();
        $db = Database::getInstance();

        $activeYear = $lycee_id ? AnneeAcademique::findActive((int)$lycee_id) : null;

        // Sans période explicitement demandée, le rapport couvre tout l'historique.
        // La période du mois courant masquait les écritures antérieures par défaut.
        $date_debut = trim((string)($_GET['date_debut'] ?? ''));
        $date_fin = trim((string)($_GET['date_fin'] ?? ''));

        $dateCondition = static function (string $column, string $prefix, string $start, string $end): array {
            $sql = '';
            $params = [];
            if ($start !== '') {
                $sql .= " AND DATE($column) >= :{$prefix}_start";
                $params[$prefix . '_start'] = $start;
            }
            if ($end !== '') {
                $sql .= " AND DATE($column) <= :{$prefix}_end";
                $params[$prefix . '_end'] = $end;
            }
            return [$sql, $params];
        };

        // 1. Totaux par type
        [$inscriptionDates, $inscriptionDateParams] = $dateCondition('date_inscription', 'i1', $date_debut, $date_fin);
        [$mensualiteDates, $mensualiteDateParams] = $dateCondition('md.date_paiement', 'm1', $date_debut, $date_fin);
        $stmt = $db->prepare("
            SELECT type, SUM(montant) as total
            FROM (
                SELECT 'Inscription' as type, montant_verse as montant FROM inscriptions WHERE lycee_id = :l1{$inscriptionDates} AND statut = 'valide'
                UNION ALL
                SELECT 'Mensualité' as type, md.montant FROM mensualite_details md JOIN mensualites m ON md.mensualite_id = m.id_mensualite WHERE m.lycee_id = :l2{$mensualiteDates} AND md.statut = 'valide'
            ) as t
            GROUP BY type
        ");
        $stmt->execute(array_merge(['l1' => $lycee_id, 'l2' => $lycee_id], $inscriptionDateParams, $mensualiteDateParams));
        $statsType = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 2. Totaux par mode de paiement
        [$inscriptionDates, $inscriptionDateParams] = $dateCondition('date_inscription', 'i2', $date_debut, $date_fin);
        [$mensualiteDates, $mensualiteDateParams] = $dateCondition('md.date_paiement', 'm2', $date_debut, $date_fin);
        $stmt = $db->prepare("
            SELECT mode, SUM(montant) as total
            FROM (
                SELECT 'Espèces' as mode, montant_verse as montant FROM inscriptions WHERE lycee_id = :l1{$inscriptionDates} AND statut = 'valide'
                UNION ALL
                SELECT mode_paiement as mode, montant FROM mensualite_details md JOIN mensualites m ON md.mensualite_id = m.id_mensualite WHERE m.lycee_id = :l2{$mensualiteDates} AND md.statut = 'valide'
            ) as t
            GROUP BY mode
        ");
        $stmt->execute(array_merge(['l1' => $lycee_id, 'l2' => $lycee_id], $inscriptionDateParams, $mensualiteDateParams));
        $statsMode = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Évolution quotidienne
        [$inscriptionDates, $inscriptionDateParams] = $dateCondition('date_inscription', 'i3', $date_debut, $date_fin);
        [$mensualiteDates, $mensualiteDateParams] = $dateCondition('md.date_paiement', 'm3', $date_debut, $date_fin);
        $stmt = $db->prepare("
            SELECT date, SUM(montant) as total
            FROM (
                SELECT DATE(date_inscription) as date, montant_verse as montant FROM inscriptions WHERE lycee_id = :l1{$inscriptionDates} AND statut = 'valide'
                UNION ALL
                SELECT DATE(md.date_paiement) as date, md.montant FROM mensualite_details md JOIN mensualites m ON md.mensualite_id = m.id_mensualite WHERE m.lycee_id = :l2{$mensualiteDates} AND md.statut = 'valide'
            ) as t
            GROUP BY date
            ORDER BY date ASC
        ");
        $stmt->execute(array_merge(['l1' => $lycee_id, 'l2' => $lycee_id], $inscriptionDateParams, $mensualiteDateParams));
        $evolutionQuotidienne = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 4. Financial Situation per Class and Annual Situation
        $classesFinances = [];
        $grandExpected = 0.00;
        $grandPaid = 0.00;
        $grandRemaining = 0.00;

        if ($activeYear) {
            $classes = Classe::findAll($lycee_id);

            foreach ($classes as $c) {
                $classeId = $c['id_classe'];

                // Get students in this class for the active year
                $stmt = $db->prepare("
                    SELECT e.id_eleve
                    FROM eleves e
                    JOIN etudes et ON e.id_eleve = et.eleve_id
                    WHERE et.classe_id = :classe_id
                    AND et.annee_academique_id = :annee_id
                    AND (et.status = 'active' OR et.status = 'en_attente_paiement')
                ");
                $stmt->execute(['classe_id' => $classeId, 'annee_id' => $activeYear['id']]);
                $studentsInClass = $stmt->fetchAll(PDO::FETCH_COLUMN);

                $expectedClass = 0.00;
                $remainingClass = 0.00;
                $paidClass = 0.00;

                foreach ($studentsInClass as $sId) {
                    $status = FinancialStatusService::getStudentFinancialStatus($sId, $activeYear['id']);
                    if ($status) {
                        $fees = FinanceService::calculateStudentFees($sId);
                        if ($fees) {
                            $monthlyPaid = 0.00;
                            foreach ($status['details_mensualites'] as $dm) {
                                $monthlyPaid += (float)$dm['verse'];
                            }

                            $inscriptionExpected = $fees['inscription_ajustee'];
                            $inscription = Inscription::findByEleveAndAnnee($sId, $activeYear['id'], $lycee_id);
                            $options = $inscription ? json_decode($inscription['details_frais'] ?? '[]', true) : [];
                            if (!empty($options['logo'])) $inscriptionExpected += $fees['logo_ajustee'];
                            if (!empty($options['carte'])) $inscriptionExpected += $fees['carte_ajustee'];

                            $inscriptionPaid = ($inscription && ($inscription['statut'] ?? 'valide') === 'valide') ? (float)$inscription['montant_verse'] : 0.00;

                            $studentPaid = $inscriptionPaid + $monthlyPaid;
                            $studentReste = (float)$status['total_reste'];
                            $studentExpected = $studentPaid + $studentReste;

                            $expectedClass += $studentExpected;
                            $paidClass += $studentPaid;
                            $remainingClass += $studentReste;
                        }
                    }
                }

                if ($expectedClass > 0 || $paidClass > 0 || $remainingClass > 0) {
                    $classesFinances[] = [
                        'classe_id' => $classeId,
                        'nom_classe' => Classe::getFormattedName($c),
                        'expected' => $expectedClass,
                        'paid' => $paidClass,
                        'remaining' => $remainingClass,
                        'rate' => $expectedClass > 0 ? ($paidClass / $expectedClass) * 100 : 100
                    ];

                    $grandExpected += $expectedClass;
                    $grandPaid += $paidClass;
                    $grandRemaining += $remainingClass;
                }
            }
        }

        View::render('comptabilite/rapports/index', [
            'title' => _("Rapports Financiers & États Comptables"),
            'statsType' => $statsType,
            'statsMode' => $statsMode,
            'evolution' => $evolutionQuotidienne,
            'classesFinances' => $classesFinances,
            'grandExpected' => $grandExpected,
            'grandPaid' => $grandPaid,
            'grandRemaining' => $grandRemaining,
            'activeYear' => $activeYear,
            'filters' => [
                'date_debut' => $date_debut,
                'date_fin' => $date_fin
            ]
        ]);
    }
}
?>
