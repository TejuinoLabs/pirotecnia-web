<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\ExperienceLevel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserController extends Controller
{
    //

    public function index(){return redirect('/authorization');}
    public function create(){return redirect('/authorization');}
    public function edit($id){return redirect('/authorization');}
    public function show($id){return redirect('/authorization');}
    public function store(Request $request){app(\App\Services\Authorization\AuthorizationAdmin::class)->user($request->user(),$request->all());return redirect('/authorization');}
    public function update(Request $request,$id){app(\App\Services\Authorization\AuthorizationAdmin::class)->user($request->user(),$request->all(),(int)$id);return redirect('/authorization');}
    public function destroy($id){$u=User::findOrFail($id);app(\App\Services\Authorization\AuthorizationAdmin::class)->user(auth()->user(),['name'=>$u->name,'email'=>$u->email,'phone'=>$u->phone,'status'=>'inactive','reason'=>request('reason')],(int)$id);return redirect('/authorization');}

    public function indexEmployees()
    {
        $employees = Employee::with('experienceLevel')
            ->orderBy('name')
            ->get();
        $itemActive = 3;

        return view('panel.employees.index', compact('employees', 'itemActive'));
    }

    public function createEmployee()
    {
        $experienceLevels = ExperienceLevel::orderBy('name')->get();

        return view('panel.employees.create', compact('experienceLevels'));
    }

    public function storeEmployee(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'email' => 'required|email|unique:employees,email',
            'phone' => 'required',
            'experience_level' => 'required|exists:experience_levels,id',
            'salary' => 'nullable',
            'photo' => 'nullable|image|max:2048',
        ]);

        $employee = new Employee;
        $employee->name = $request->name;
        $employee->email = $request->email;
        $employee->phone = $request->phone;
        $employee->address = $request->address ?: '';
        $employee->salary = $this->normalizeAmount((string) $request->salary);

        if ($request->experience_level != '') {
            $employee->experienceLevel()->associate($request->experience_level);
        }
        $employee->save();

        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            $fileName = time().'_'.$file->getClientOriginalName();
            $file->storeAs('public/employees/'.$employee->id, $fileName);
            $employee->photo = $fileName;
            $employee->save();
        }

        return redirect()->route('employees.index');
    }

    public function editEmployee($id)
    {
        $employee = Employee::findOrFail($id);
        $experienceLevels = ExperienceLevel::orderBy('name')->get();

        return view('panel.employees.create', compact('employee', 'experienceLevels'));
    }

    public function updateEmployee(Request $request, $id)
    {
        $employee = Employee::findOrFail($id);

        $request->validate([
            'name' => 'required',
            'email' => 'required|email|unique:employees,email,'.$employee->id,
            'phone' => 'required',
            'experience_level' => 'required|exists:experience_levels,id',
            'salary' => 'nullable',
            'photo' => 'nullable|image|max:2048',
        ]);

        $employee->name = $request->name;
        $employee->email = $request->email;
        $employee->phone = $request->phone;
        $employee->address = $request->address ?: '';
        $employee->salary = $this->normalizeAmount((string) $request->salary);
        $employee->experienceLevel()->associate($request->experience_level);
        $employee->save();

        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            $fileName = time().'_'.$file->getClientOriginalName();
            $file->storeAs('public/employees/'.$employee->id, $fileName);
            $employee->photo = $fileName;
            $employee->save();
        }

        return redirect()->route('employees.index');
    }

    public function destroyEmployee($id)
    {
        $employee = Employee::find($id);
        $employee->delete();

        return redirect()->route('employees.index');
    }

    public function showEmployee($id)
    {
        $employee = Employee::find($id);

        return view('panel.employees.show', compact('employee'));
    }

    private function normalizeAmount(string $value): string
    {
        $normalized = preg_replace('/[^0-9\-\.,]/', '', trim($value));

        if ($normalized === null || $normalized === '' || $normalized === '-') {
            return '0';
        }

        return (string) ((float) str_replace(',', '', $normalized));
    }
}
