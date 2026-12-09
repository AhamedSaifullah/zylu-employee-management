import '../../../core/network/api_client.dart';

class Employee {
  Employee.fromJson(Json json)
    : id = json['id'] as int,
      code = json['employee_code'] as String,
      name = json['name'] as String,
      email = json['email'] as String,
      department = json['department'] as String,
      designation = json['designation'] as String,
      joiningDate = json['joining_date'] as String,
      active = json['is_active'] as bool,
      years = json['tenure_years'] as int,
      months = json['tenure_months'] as int,
      longServing = json['is_long_serving'] as bool;

  final int id;
  final String code, name, email, department, designation, joiningDate;
  final bool active, longServing;
  final int years, months;

  Json get editableValues => {
    'name': name,
    'email': email,
    'department': department,
    'designation': designation,
    'joining_date': joiningDate,
    'is_active': active,
  };
}
