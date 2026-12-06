<?php

// SPDX-FileCopyrightText: 2026 Corey Koval <support@fielddaycommander.org>
// SPDX-License-Identifier: GPL-3.0-or-later

namespace App\Enums;

/**
 * A position box on FEMA's ICS-203 Organization Assignment List that a shift
 * role can fill. Roles without one are listed as agency or organization
 * representatives.
 */
enum IcsPosition: string
{
    case IncidentCommander = 'incident_commander';
    case DeputyIncidentCommander = 'deputy_incident_commander';
    case SafetyOfficer = 'safety_officer';
    case PublicInformationOfficer = 'public_information_officer';
    case LiaisonOfficer = 'liaison_officer';
    case PlanningChief = 'planning_chief';
    case PlanningDeputy = 'planning_deputy';
    case ResourcesUnit = 'resources_unit';
    case SituationUnit = 'situation_unit';
    case DocumentationUnit = 'documentation_unit';
    case DemobilizationUnit = 'demobilization_unit';
    case TechnicalSpecialist = 'technical_specialist';
    case LogisticsChief = 'logistics_chief';
    case LogisticsDeputy = 'logistics_deputy';
    case SupportBranchDirector = 'support_branch_director';
    case SupplyUnit = 'supply_unit';
    case FacilitiesUnit = 'facilities_unit';
    case GroundSupportUnit = 'ground_support_unit';
    case ServiceBranchDirector = 'service_branch_director';
    case CommunicationsUnit = 'communications_unit';
    case MedicalUnit = 'medical_unit';
    case FoodUnit = 'food_unit';
    case OperationsChief = 'operations_chief';
    case OperationsDeputy = 'operations_deputy';
    case StagingArea = 'staging_area';
    case BranchDirector = 'branch_director';
    case BranchDeputy = 'branch_deputy';
    case DivisionGroup = 'division_group';
    case AirOperationsBranchDirector = 'air_operations_branch_director';
    case FinanceChief = 'finance_chief';
    case FinanceDeputy = 'finance_deputy';
    case TimeUnit = 'time_unit';
    case ProcurementUnit = 'procurement_unit';
    case CompensationClaimsUnit = 'compensation_claims_unit';
    case CostUnit = 'cost_unit';

    /**
     * The section of the form the position sits in.
     */
    public function section(): string
    {
        return match ($this) {
            self::IncidentCommander, self::DeputyIncidentCommander, self::SafetyOfficer,
            self::PublicInformationOfficer, self::LiaisonOfficer => 'Command Staff',
            self::PlanningChief, self::PlanningDeputy, self::ResourcesUnit, self::SituationUnit,
            self::DocumentationUnit, self::DemobilizationUnit, self::TechnicalSpecialist => 'Planning',
            self::LogisticsChief, self::LogisticsDeputy, self::SupportBranchDirector, self::SupplyUnit,
            self::FacilitiesUnit, self::GroundSupportUnit, self::ServiceBranchDirector,
            self::CommunicationsUnit, self::MedicalUnit, self::FoodUnit => 'Logistics',
            self::OperationsChief, self::OperationsDeputy, self::StagingArea, self::BranchDirector,
            self::BranchDeputy, self::DivisionGroup, self::AirOperationsBranchDirector => 'Operations',
            self::FinanceChief, self::FinanceDeputy, self::TimeUnit, self::ProcurementUnit,
            self::CompensationClaimsUnit, self::CostUnit => 'Finance/Administration',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::IncidentCommander => 'Incident Commander',
            self::DeputyIncidentCommander => 'Deputy Incident Commander',
            self::SafetyOfficer => 'Safety Officer',
            self::PublicInformationOfficer => 'Public Information Officer',
            self::LiaisonOfficer => 'Liaison Officer',
            self::PlanningChief, self::LogisticsChief, self::OperationsChief, self::FinanceChief => 'Section Chief',
            self::PlanningDeputy, self::LogisticsDeputy, self::OperationsDeputy, self::FinanceDeputy => 'Section Deputy',
            self::ResourcesUnit => 'Resources Unit',
            self::SituationUnit => 'Situation Unit',
            self::DocumentationUnit => 'Documentation Unit',
            self::DemobilizationUnit => 'Demobilization Unit',
            self::TechnicalSpecialist => 'Technical Specialist',
            self::SupportBranchDirector => 'Support Branch Director',
            self::SupplyUnit => 'Supply Unit',
            self::FacilitiesUnit => 'Facilities Unit',
            self::GroundSupportUnit => 'Ground Support Unit',
            self::ServiceBranchDirector => 'Service Branch Director',
            self::CommunicationsUnit => 'Communications Unit',
            self::MedicalUnit => 'Medical Unit',
            self::FoodUnit => 'Food Unit',
            self::StagingArea => 'Staging Area',
            self::BranchDirector => 'Branch Director',
            self::BranchDeputy => 'Branch Deputy',
            self::DivisionGroup => 'Division/Group',
            self::AirOperationsBranchDirector => 'Air Operations Branch Director',
            self::TimeUnit => 'Time Unit',
            self::ProcurementUnit => 'Procurement Unit',
            self::CompensationClaimsUnit => 'Comp/Claims Unit',
            self::CostUnit => 'Cost Unit',
        };
    }

    /**
     * "Logistics: Communications Unit", for pickers.
     */
    public function fullLabel(): string
    {
        return $this->section().': '.$this->label();
    }

    /**
     * Picker options in form order.
     *
     * @return list<array{id: string, name: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $position): array => ['id' => $position->value, 'name' => $position->fullLabel()], self::cases());
    }
}
