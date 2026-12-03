<div class="row g-2 mb-2">
    <label class="col-sm-4 form-label">Instruction received
        <input class="form-control form-control-sm" type="date" name="instructionDate" required
            max="<?php echo Template::escapeAttr($today); ?>" value="<?php echo Template::escapeAttr($instructionDate); ?>">
    </label>
    <label class="col-sm-6 form-label">Who won the instruction?
        <select class="form-select form-select-sm" name="acquirer" required>
            <option value="">Select contributor</option>
            <option value="unknown">Unknown</option>
            <?php if (!empty($retainedContributor) && !in_array($retainedContributor['userID'], array_column($people, 'userID'))): ?>
                <option value="<?php echo (int)$retainedContributor['userID']; ?>"><?php echo Template::escapeHtml($retainedContributor['label']); ?></option>
            <?php endif; ?>
            <?php foreach ($people as $person): ?>
                <option value="<?php echo (int) $person['userID']; ?>"><?php echo Template::escapeHtml(trim($person['firstName'].' '.$person['lastName'])); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</div>
