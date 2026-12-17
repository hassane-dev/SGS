<?php

require_once __DIR__ . '/../models/AnneeAcademique.php';
require_once __DIR__ . '/../models/Classe.php';
require_once __DIR__ . '/../models/Cycle.php';
require_once __DIR__ . '/../models/Lycee.php';
require_once __DIR__ . '/../models/JournalComptable.php';
require_once __DIR__ . '/../core/Auth.php';
require_once __DIR__ . '/../core/View.php';

class JournalComptableController {

    private function checkAccess($action = 'view', $resource = 'journal') {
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
        $this->checkAccess('view');
        require_once __DIR__ . '/PaiementController.php';
        (new PaiementController())->journal();
    }

    public function grandLivre() {
        $this->checkAccess('view', 'grand_livre');
        $lycee_id = Auth::getLyceeId();
        $db = Database::getInstance();

        require_once __DIR__ . '/../services/GrandLivreService.php';

        // Fetch list of all accounts for the selector
        $stmt_c = $db->prepare("
            SELECT cc.id, cc.numero, cc.libelle
            FROM comptes_comptables cc
            WHERE cc.actif = 1
            ORDER BY CASE WHEN EXISTS (
                SELECT 1
                FROM ecritures_comptables e
                JOIN pieces_comptables p ON p.id = e.piece_comptable_id
                WHERE e.compte_comptable_id = cc.id
                  AND p.lycee_id = :lycee_id
                  AND p.statut <> 'brouillon'
            ) THEN 0 ELSE 1 END, cc.numero ASC
        ");
        $stmt_c->execute(['lycee_id' => $lycee_id]);
        $comptes = $stmt_c->fetchAll(PDO::FETCH_ASSOC);

        $selected_compte_id = $_GET['compte_id'] ?? (!empty($comptes) ? $comptes[0]['id'] : null);
        $date_debut = $_GET['date_debut'] ?? null;
        $date_fin = $_GET['date_fin'] ?? null;

        $account_details = null;
        if ($selected_compte_id) {
            $account_details = GrandLivreService::getAccountDetails((int)$selected_compte_id, $date_debut, $date_fin, (int)$lycee_id);
        }

        View::render('comptabilite/journal/grand_livre', [
            'title' => _("Grand Livre Général"),
            'comptes' => $comptes,
            'selected_compte_id' => $selected_compte_id,
            'account_details' => $account_details,
            'filters' => [
                'date_debut' => $date_debut,
                'date_fin' => $date_fin
            ]
        ]);
    }

    public function balance() {
        $this->checkAccess('view', 'balance');
        $lycee_id = Auth::getLyceeId();

        require_once __DIR__ . '/../services/BalanceService.php';

        $date_debut = $_GET['date_debut'] ?? null;
        $date_fin = $_GET['date_fin'] ?? null;

        $balance_data = BalanceService::getBalanceData($lycee_id, $date_debut, $date_fin);

        View::render('comptabilite/journal/balance', [
            'title' => _("Balance Générale des Comptes"),
            'balance_data' => $balance_data,
            'filters' => [
                'date_debut' => $date_debut,
                'date_fin' => $date_fin
            ]
        ]);
    }
}
?>
