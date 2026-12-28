<?php

namespace App\Policies;

use App\Models\Competency;
use App\Models\LearningDomain;
use App\Models\User;

class CompetencyPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isSuperAdmin() ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isManager() || $user->isTeacher();
    }

    public function view(User $user, Competency $competency): bool
    {
        return (new LearningDomainPolicy)->view($user, $competency->learningDomain);
    }

    public function createForDomain(User $user, LearningDomain $domain): bool
    {
        return (new LearningDomainPolicy)->update($user, $domain);
    }

    public function update(User $user, Competency $competency): bool
    {
        return (new LearningDomainPolicy)->update($user, $competency->learningDomain);
    }

    public function delete(User $user, Competency $competency): bool
    {
        return $this->update($user, $competency);
    }
}
