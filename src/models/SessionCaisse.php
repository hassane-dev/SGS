<?php

require_once __DIR__ . '/../config/database.php';

class SessionCaisse {

    public static function findById($id) {
        $db = Database::getInstance();
        $stmt = $db->prepare("SELECT * FROM sessions_caisse WHERE id = :id");
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function findActiveByCompte($compteId) {
        $db = Database::getInstance();
        $stmt = $db->prepare("
            SELECT * FROM sessions_caisse
            WHERE compte_id = :compte_id AND statut IN ('ouverte', 'fermee_a_valider')
            LIMIT 1
        ");
        $stmt->execute(['compte_id' => $compteId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function findOpenByCompte($compteId) {
        $db = Database::getInstance();
        $stmt = $db->prepare("
            SELECT * FROM sessions_caisse
            WHERE compte_id = :compte_id AND statut = 'ouverte'
            LIMIT 1
        ");
        $stmt->execute(['compte_id' => $compteId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function findActiveByUser($userId, $lyceeId) {
        $db = Database::getInstance();
        $stmt = $db->prepare("
            SELECT s.*, c.nom_compte
            FROM sessions_caisse s
            JOIN comptes_financiers c ON s.compte_id = c.id
            WHERE s.user_id = :user_id AND s.lycee_id = :lycee_id AND s.statut = 'ouverte'
            LIMIT 1
        ");
        $stmt->execute(['user_id' => $userId, 'lycee_id' => $lyceeId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function ouvrir($data) {
        $db = Database::getInstance();

        // 1. Strict Vault Block: Opening a session on a vault account (est_coffre = 1) is strictly forbidden
        $compte = CompteFinancier::findById($data['compte_id']);
        if (!$compte) {
            throw new Exception("Compte financier introuvable.");
        }
        if (!empty($compte['est_coffre'])) {
            throw new Exception("Opération interdite : le Coffre Principal ne peut pas faire l'objet d'une session de caisse journalière.");
        }
        if ($compte['type_compte'] !== 'caisse') {
            throw new Exception("Une session de caisse ne peut être ouverte que sur un compte financier de type caisse.");
        }

        // 2. Multi-Cashier User Scope Guard: A cashier cannot have multiple active sessions open simultaneously
        $activeUserSession = self::findActiveByUser($data['user_id'], $data['lycee_id']);
        if ($activeUserSession) {
            throw new Exception("Vous possédez déjà une session de caisse active sur le compte '" . $activeUserSession['nom_compte'] . "'. Veuillez fermer votre session en cours avant d'en ouvrir une nouvelle.");
        }

        // 3. Safety verification: No active session must exist on the target cash account
        $active = self::findActiveByCompte($data['compte_id']);
        if ($active) {
            throw new Exception("Une session de caisse est déjà active sur ce compte financier.");
        }

        // 4. Deterministic Server-Side Last Validated Session Lookup on the Target Account
        $stmt_last = $db->prepare("
            SELECT id, user_id, fonds_caisse_conserve FROM sessions_caisse
            WHERE compte_id = :compte_id AND statut = 'fermee_validee'
            ORDER BY date_fermeture DESC, id DESC LIMIT 1
        ");
        $stmt_last->execute(['compte_id' => $data['compte_id']]);
        $row_last = $stmt_last->fetch(PDO::FETCH_ASSOC);

        $fondsSourceSessionId = null;
        $fondsSourceUserId = null;

        if ($row_last !== false) {
            $fondsSourceSessionId = (int)$row_last['id'];
            $fondsSourceUserId = (int)$row_last['user_id'];
            if ($row_last['fonds_caisse_conserve'] !== null) {
                $solde_ouverture = (float)$row_last['fonds_caisse_conserve'];
            } else {
                $solde_ouverture = (float)($data['solde_ouverture'] ?? 0.00);
            }
        } else {
            $solde_ouverture = (float)($data['solde_ouverture'] ?? 0.00);
        }

        // 5. Handover Proof Verification (Mandatory when inheriting preserved float > 0)
        $priseEnChargeConfirmee = !empty($data['prise_en_charge_confirmee']) ? 1 : 0;
        if ($solde_ouverture > 0 && !$priseEnChargeConfirmee && empty($data['is_historical_migration'])) {
            throw new Exception("Vous devez confirmer explicitement avoir compté et pris en charge le fonds de caisse de " . number_format($solde_ouverture, 2, ',', ' ') . " FCFA laissé dans le tiroir.");
        }

        $now = date('Y-m-d H:i:s');

        $stmt = $db->prepare("
            INSERT INTO sessions_caisse (
                lycee_id, user_id, compte_id, date_ouverture, solde_ouverture, solde_theorique, statut,
                fonds_source_session_id, fonds_source_user_id, prise_en_charge_confirmee, date_prise_en_charge
            ) VALUES (
                :lycee_id, :user_id, :compte_id, :date_ouverture, :solde_ouverture, :solde_theorique, 'ouverte',
                :fonds_source_session_id, :fonds_source_user_id, :prise_en_charge_confirmee, :date_prise_en_charge
            )
        ");

        $stmt->execute([
            'lycee_id' => $data['lycee_id'],
            'user_id' => $data['user_id'],
            'compte_id' => $data['compte_id'],
            'date_ouverture' => $now,
            'solde_ouverture' => $solde_ouverture,
            'solde_theorique' => $solde_ouverture,
            'fonds_source_session_id' => $fondsSourceSessionId,
            'fonds_source_user_id' => $fondsSourceUserId,
            'prise_en_charge_confirmee' => $priseEnChargeConfirmee,
            'date_prise_en_charge' => $priseEnChargeConfirmee ? $now : null
        ]);

        return $db->lastInsertId();
    }

    public static function cloturer($id, $solde_reel, $justificatif = '', $montant_remis = null, $fonds_caisse_conserve = null) {
        $db = Database::getInstance();
        $session = self::findById($id);
        if (!$session) {
            throw new Exception("Session de caisse introuvable.");
        }

        if ($session['statut'] !== 'ouverte') {
            throw new Exception("Seule une session de caisse ouverte peut être clôturée.");
        }

        if ($montant_remis === null) {
            // Default rule: entire cash counted is remis to vault
            $montant_remis = $solde_reel;
            $fonds_caisse_conserve = 0.00;
        }

        // Strict verification of values and invariants
        $solde_reel = (float)$solde_reel;
        $montant_remis = (float)$montant_remis;
        $fonds_caisse_conserve = (float)$fonds_caisse_conserve;

        if ($solde_reel < 0 || $montant_remis < 0 || $fonds_caisse_conserve < 0) {
            throw new Exception("Les montants déclarés de clôture ne peuvent pas être négatifs.");
        }

        if (abs($solde_reel - ($montant_remis + $fonds_caisse_conserve)) > 0.01) {
            throw new Exception("Incohérence physique détectée : le solde réel (" . number_format($solde_reel, 2) . ") doit correspondre exactement à la somme du montant remis (" . number_format($montant_remis, 2) . ") et du fonds conservé (" . number_format($fonds_caisse_conserve, 2) . ").");
        }

        $theorique = (float)$session['solde_theorique'];
        $ecart = $solde_reel - $theorique;

        if ($ecart !== 0.00 && empty($justificatif)) {
            throw new Exception("Un motif de justification est obligatoire en cas d'écart de caisse.");
        }

        $stmt = $db->prepare("
            UPDATE sessions_caisse SET
                date_fermeture = :date_fermeture,
                solde_reel = :solde_reel,
                ecart = :ecart,
                justificatif_ecart = :justificatif,
                montant_remis = :montant_remis,
                fonds_caisse_conserve = :fonds_caisse_conserve,
                statut = 'fermee_a_valider'
            WHERE id = :id
        ");

        $stmt->execute([
            'date_fermeture' => date('Y-m-d H:i:s'),
            'solde_reel' => $solde_reel,
            'ecart' => $ecart,
            'justificatif' => $justificatif,
            'montant_remis' => $montant_remis,
            'fonds_caisse_conserve' => $fonds_caisse_conserve,
            'id' => $id
        ]);

        return $ecart;
    }

    public static function approuver($id, $valide_par, $motif_validation) {
        $db = Database::getInstance();
        $inTransaction = $db->inTransaction();

        if (!$inTransaction) {
            $db->beginTransaction();
        }

        try {
            $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

            // 1. SELECT FOR UPDATE to acquire locks in strict sequential order
            // A. Lock session
            $sql = "SELECT * FROM sessions_caisse WHERE id = :id";
            if ($driver !== 'sqlite') { $sql .= " FOR UPDATE"; }
            $stmt = $db->prepare($sql);
            $stmt->execute(['id' => $id]);
            $session = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$session) {
                throw new Exception("Session de caisse introuvable.");
            }

            if ($session['statut'] !== 'fermee_a_valider') {
                throw new Exception("Seule une session à l'état 'En attente de validation' peut être approuvée.");
            }

            // B. Lock cash account of the session
            $sql_compte = "SELECT * FROM comptes_financiers WHERE id = :id";
            if ($driver !== 'sqlite') { $sql_compte .= " FOR UPDATE"; }
            $stmt_cf = $db->prepare($sql_compte);
            $stmt_cf->execute(['id' => $session['compte_id']]);
            $caisse = $stmt_cf->fetch(PDO::FETCH_ASSOC);

            if (!$caisse) {
                throw new Exception("Compte financier de la caisse introuvable.");
            }

            // C. Lock Main Vault of the Lycée
            require_once __DIR__ . '/CompteFinancier.php';
            $coffreId = CompteFinancier::findCoffreByLycee($session['lycee_id']);
            if (!$coffreId) {
                throw new Exception("Aucun Coffre Principal n'est configuré pour ce lycée. Veuillez configurer le Coffre dans les comptes financiers.");
            }

            $stmt_co = $db->prepare($sql_compte);
            $stmt_co->execute(['id' => $coffreId]);
            $coffre = $stmt_co->fetch(PDO::FETCH_ASSOC);

            if (!$coffre) {
                throw new Exception("Compte financier du Coffre Principal introuvable.");
            }

            // Check if there are multiple active vaults (sanity check)
            $stmt_all_coffres = $db->prepare("SELECT COUNT(*) FROM comptes_financiers WHERE lycee_id = :lycee_id AND est_coffre = 1 AND statut = 'actif'");
            $stmt_all_coffres->execute(['lycee_id' => $session['lycee_id']]);
            $coffresCount = (int)$stmt_all_coffres->fetchColumn();
            if ($coffresCount > 1) {
                throw new Exception("Plusieurs Coffres Principaux actifs ont été détectés pour ce lycée. Action bloquée.");
            }

            // Separation of duties check
            if ($session['user_id'] == $valide_par) {
                throw new Exception("Séparation des tâches : vous ne pouvez pas valider votre propre session de caisse.");
            }

            // FAIL-FAST validations for GL accounts
            $caisseGL = $caisse['compte_comptable_numero'] ?? '';
            $coffreGL = $coffre['compte_comptable_numero'] ?? '';

            if (empty($caisseGL)) {
                throw new Exception("Le compte comptable général associé à la caisse '" . $caisse['nom_compte'] . "' n'est pas configuré. Veuillez lier ce compte financier au plan comptable avant de valider.");
            }
            if (empty($coffreGL)) {
                throw new Exception("Le compte comptable général associé au Coffre Principal n'est pas configuré. Veuillez lier ce compte financier au plan comptable avant de valider.");
            }

            // 2. Audit de l'écart et rapprochement du solde physique.
            // L'écart compare le comptage réel au journal de la session. Il ne
            // représente pas forcément un mouvement à ajouter au compte : une
            // recette peut déjà être dans le solde du compte sans être liée à
            // cette session historique.
            $ecart = (float)$session['ecart'];
            $soldeReel = (float)($session['solde_reel'] ?? 0);
            $ajustementCompte = $soldeReel - (float)$caisse['solde_courant'];
            $ecartSignificatif = abs($ecart) > 0.01;
            $ajustementSignificatif = abs($ajustementCompte) > 0.01;

            if ($ecartSignificatif || $ajustementSignificatif) {
                $type_ecart = $ecartSignificatif
                    ? ($ecart > 0 ? 'positif' : 'negatif')
                    : ($ajustementCompte > 0 ? 'positif' : 'negatif');
                $montant_ecart = $ecartSignificatif ? abs($ecart) : abs($ajustementCompte);
                $reference_audit = 'REG-SESSION-' . $session['id'] . '-' . time() . '-' . rand(1000, 9999);
                $motifAudit = trim((string)$motif_validation);
                if ($motifAudit === '') {
                    $motifAudit = "Régularisation d'écart : " . ($session['justificatif_ecart'] ?? '');
                }
                $motifAudit .= ($motifAudit !== '' ? "\n" : '') . sprintf(
                    "Écart déclaré : %+.2f FCFA; solde du compte avant validation : %.2f FCFA; ajustement réellement appliqué au compte : %+.2f FCFA.",
                    $ecart,
                    (float)$caisse['solde_courant'],
                    $ajustementCompte
                );

                // Insert into regularisations_ecarts
                $stmt_reg = $db->prepare("
                    INSERT INTO regularisations_ecarts (
                        lycee_id, session_caisse_id, montant, type_ecart, motif, constate_par, approuve_par, reference_audit
                    ) VALUES (
                        :lycee_id, :session_caisse_id, :montant, :type_ecart, :motif, :constate_par, :approuve_par, :reference_audit
                    )
                ");

                $stmt_reg->execute([
                    'lycee_id' => $session['lycee_id'],
                    'session_caisse_id' => $session['id'],
                    'montant' => $montant_ecart,
                    'type_ecart' => $type_ecart,
                    'motif' => $motifAudit,
                    'constate_par' => $session['user_id'],
                    'approuve_par' => $valide_par,
                    'reference_audit' => $reference_audit
                ]);

                $regularisationId = $db->lastInsertId();

                // Ne modifier le compte que du montant nécessaire pour le
                // rapprocher du comptage réel. L'écart reste tracé ci-dessus,
                // mais ne recrédite pas une recette déjà présente au solde.
                if ($ajustementSignificatif) {
                    require_once __DIR__ . '/TreasuryService.php';
                    TreasuryService::registerMovement([
                        'lycee_id' => $session['lycee_id'],
                        'compte_id' => $session['compte_id'],
                        'session_caisse_id' => $session['id'],
                        'type_mouvement' => $ajustementCompte > 0 ? 'entree' : 'sortie',
                        'montant' => abs($ajustementCompte),
                        'mode_paiement' => 'Espèces',
                        'reference_transaction' => $reference_audit,
                        'source_type' => 'regularisations_ecarts',
                        'source_id' => $regularisationId,
                        'evenement_type' => 'correction',
                        'motif' => "Rapprochement du solde physique de la Session N°" . $session['id'],
                        'user_id' => $valide_par
                    ]);

                    // L'écriture comptable suit le mouvement réellement appliqué,
                    // pas l'écart théorique qui peut déjà être dans le compte.
                    require_once __DIR__ . '/../services/ComptabiliteService.php';
                    ComptabiliteService::genererEcritureAutomatique(
                        $ajustementCompte > 0 ? 'ecart_positif' : 'ecart_negatif',
                        abs($ajustementCompte),
                        $session['lycee_id'],
                        (string)$session['id'],
                        $valide_par,
                        'regularisations_ecarts',
                        $regularisationId,
                        date('Y-m-d')
                    );
                }
            }

            // 3. Traitement de la Remise au Coffre Principal
            $montantRemis = isset($session['montant_remis']) ? (float)$session['montant_remis'] : null;
            if ($montantRemis === null) {
                // If NULL (old historic session), default to 0.00 to bypass
                $montantRemis = 0.00;
            }

            if ($montantRemis > 0) {
                require_once __DIR__ . '/TreasuryService.php';

                // A. Register outgoing cash flow from Caisse
                TreasuryService::registerMovement([
                    'lycee_id' => $session['lycee_id'],
                    'compte_id' => $session['compte_id'],
                    'session_caisse_id' => $session['id'],
                    'type_mouvement' => 'sortie',
                    'montant' => $montantRemis,
                    'mode_paiement' => 'Espèces',
                    'reference_transaction' => 'REM-' . $session['id'],
                    'source_type' => 'sessions_caisse',
                    'source_id' => $session['id'],
                    'evenement_type' => 'remise_coffre_sortie',
                    'motif' => "Remise de fonds de caisse de la Session N°" . $session['id'] . " au Coffre Principal",
                    'user_id' => $valide_par
                ]);

                // B. Register incoming cash flow into Vault
                TreasuryService::registerMovement([
                    'lycee_id' => $session['lycee_id'],
                    'compte_id' => $coffreId,
                    'session_caisse_id' => $session['id'],
                    'type_mouvement' => 'entree',
                    'montant' => $montantRemis,
                    'mode_paiement' => 'Espèces',
                    'reference_transaction' => 'REM-' . $session['id'],
                    'source_type' => 'sessions_caisse',
                    'source_id' => $session['id'],
                    'evenement_type' => 'remise_coffre_entree',
                    'motif' => "Réception remise de fonds de la Session N°" . $session['id'],
                    'user_id' => $valide_par
                ]);

                // C. Generate Double Entry Accounting Piece
                require_once __DIR__ . '/../services/ComptabiliteService.php';
                ComptabiliteService::genererEcritureAutomatique(
                    'remise_coffre',
                    $montantRemis,
                    $session['lycee_id'],
                    (string)$session['id'],
                    $valide_par,
                    'sessions_caisse',
                    $session['id'],
                    date('Y-m-d'),
                    [
                        'compte_debit_numero' => $coffreGL,
                        'compte_credit_numero' => $caisseGL
                    ]
                );
            }

            // 4. Update sessions_caisse state
            $stmt_up = $db->prepare("
                UPDATE sessions_caisse SET
                    statut = 'fermee_validee',
                    valide_par = :valide_par,
                    valide_le = :valide_le
                WHERE id = :id
            ");

            $stmt_up->execute([
                'valide_par' => $valide_par,
                'valide_le' => date('Y-m-d H:i:s'),
                'id' => $id
            ]);

            if (!$inTransaction) {
                $db->commit();
            }
            return true;
        } catch (Exception $e) {
            if (!$inTransaction) {
                $db->rollBack();
            }
            throw $e;
        }
    }
}
?>
