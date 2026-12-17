<?php
$title = _('Grand Livre Général');
require_once __DIR__ . '/../../layouts/header_able.php';
require_once __DIR__ . '/../../layouts/sidebar_able.php';
$ecritures = $account_details['ecritures'] ?? [];
?>

<div class="pc-container">
    <div class="pc-content">
        <div class="page-header">
            <div class="page-block">
                <div class="row align-items-center">
                    <div class="col-md-12">
                        <div class="page-header-title">
                            <h5 class="m-b-10"><?= htmlspecialchars($title) ?></h5>
                        </div>
                        <ul class="breadcrumb">
                            <li class="breadcrumb-item"><a href="/home"><?= _('Tableau de Bord') ?></a></li>
                            <li class="breadcrumb-item" aria-current="page"><?= _('Grand Livre') ?></li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header"><h5 class="mb-0"><?= _('Filtrer le grand livre') ?></h5></div>
            <div class="card-body">
                <form method="GET" action="/grand-livre" class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <label for="compte_id" class="form-label"><?= _('Compte comptable') ?></label>
                        <select name="compte_id" id="compte_id" class="form-select" required>
                            <?php foreach ($comptes as $compte): ?>
                                <option value="<?= (int)$compte['id'] ?>" <?= (string)$compte['id'] === (string)$selected_compte_id ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($compte['numero'] . ' — ' . $compte['libelle']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label for="date_debut" class="form-label"><?= _('Du') ?></label>
                        <input type="date" id="date_debut" name="date_debut" class="form-control" value="<?= htmlspecialchars((string)($filters['date_debut'] ?? '')) ?>">
                    </div>
                    <div class="col-md-2">
                        <label for="date_fin" class="form-label"><?= _('Au') ?></label>
                        <input type="date" id="date_fin" name="date_fin" class="form-control" value="<?= htmlspecialchars((string)($filters['date_fin'] ?? '')) ?>">
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary w-100"><i class="ph-duotone ph-magnifying-glass me-1"></i><?= _('Afficher') ?></button>
                    </div>
                </form>
            </div>
        </div>

        <?php if ($account_details): ?>
            <div class="row mb-4">
                <div class="col-md-6">
                    <div class="card h-100"><div class="card-body">
                        <div class="text-muted mb-1"><?= _('Compte') ?></div>
                        <h5 class="mb-0"><?= htmlspecialchars($account_details['compte']['numero'] . ' — ' . $account_details['compte']['libelle']) ?></h5>
                    </div></div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100"><div class="card-body">
                        <div class="text-muted mb-1"><?= _('Solde initial') ?></div>
                        <div class="fs-5 fw-bold"><?= number_format((float)$account_details['solde_initial'], 2, ',', ' ') ?> FCFA</div>
                    </div></div>
                </div>
                <div class="col-md-3">
                    <div class="card h-100"><div class="card-body">
                        <div class="text-muted mb-1"><?= _('Solde final') ?></div>
                        <div class="fs-5 fw-bold"><?= number_format((float)$account_details['solde_final'], 2, ',', ' ') ?> FCFA</div>
                    </div></div>
                </div>
            </div>

            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><?= _('Écritures du compte') ?></h5>
                    <span class="text-muted"><?= count($ecritures) ?> <?= _('écriture(s)') ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead><tr>
                                <th><?= _('Date') ?></th>
                                <th><?= _('Pièce') ?></th>
                                <th><?= _('Journal') ?></th>
                                <th><?= _('Libellé') ?></th>
                                <th class="text-end"><?= _('Débit') ?></th>
                                <th class="text-end"><?= _('Crédit') ?></th>
                                <th class="text-end"><?= _('Solde progressif') ?></th>
                            </tr></thead>
                            <tbody>
                                <?php if (!$ecritures): ?>
                                    <tr><td colspan="7" class="text-center text-muted py-4"><?= _('Aucune écriture pour ce compte sur la période sélectionnée.') ?></td></tr>
                                <?php else: ?>
                                    <?php foreach ($ecritures as $ecriture): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($ecriture['date_piece']) ?></td>
                                            <td><?= htmlspecialchars($ecriture['numero_piece']) ?></td>
                                            <td><?= htmlspecialchars($ecriture['journal_code']) ?></td>
                                            <td><?= htmlspecialchars($ecriture['libelle_ligne']) ?></td>
                                            <td class="text-end"><?= number_format((float)$ecriture['debit'], 2, ',', ' ') ?></td>
                                            <td class="text-end"><?= number_format((float)$ecriture['credit'], 2, ',', ' ') ?></td>
                                            <td class="text-end fw-semibold"><?= number_format((float)$ecriture['solde_progressif'], 2, ',', ' ') ?> FCFA</td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div class="alert alert-info" role="status"><?= _('Aucun compte comptable disponible pour cet établissement.') ?></div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../../layouts/footer_able.php'; ?>
