<?php 

namespace App\Infraestructure\Persistence\Eloquent\Mappers;

use App\Domain\Employees\Dashboard\Entities\Employee;

class EmployeeMapper {
    public static function fromModel(object $model): Employee {
        return new Employee(
            id: $model->id,
            name: $model->name,
            email: $model->email,
            phone: $model->phone,
            address: (string) $model->address,
            salary: (string) $model->salary,
            photo: $model->photo,
            experienceLevel: $model->experienceLevel?->name ?? ''
        );
    }
}